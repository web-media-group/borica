<?php

declare(strict_types=1);

namespace IvoWmg\Borica;

use DateTimeImmutable;
use DateTimeZone;
use IvoWmg\Borica\Exceptions\BoricaException;
use IvoWmg\Borica\Exceptions\OutcomeUnknownException;
use IvoWmg\Borica\Logging\Logs;
use IvoWmg\Borica\Logging\Redactor;
use IvoWmg\Borica\Responses\Response;
use IvoWmg\Borica\Responses\ResponseParser;
use IvoWmg\Borica\Signature\SignatureBuilder;
use IvoWmg\Borica\Signature\Signs;
use SensitiveParameter;
use Throwable;

/**
 * The gateway.
 *
 * Browser-delivered requests ([[registration]], [[initialTokenized]]) return a
 * field array for an auto-submitting form; the customer goes to their bank and
 * the result arrives at BACKREF. Server-to-server calls ([[complete]],
 * [[reverse]], [[refund]], [[status]], [[charge]]) answer directly.
 */
class Borica
{
    /** @param array<string, mixed> $config */
    public function __construct(
        private readonly array $config,
        private readonly Signs $signer,
        private readonly ?HttpClient $http = null,
        private readonly ?Logs $log = null,
    ) {}

    // ── Browser-delivered ────────────────────────────────────────────────────

    /**
     * A one-off payment: sale or pre-authorization.
     *
     * The cardholder data is not optional: name and e-mail are mandatory since
     * v5.0 of the specification, the address since v7.0.
     *
     * Keep the returned ORDER and NONCE with the payment: they are how the
     * callback is matched to it. See [[Response::answers]].
     *
     * @param  string|null  $orderNumber  The shop's own order number, up to 16
     *                                    characters, for the bank statement.
     * @param  string|null  $mpay  Which payment methods to show, from [[Mpay]].
     * @param  string|null  $language  BG or EN, for the bank's page. BG if left out.
     * @return array<string, string> POST these to the gateway URL.
     */
    public function registration(
        string $trtype,
        string $order,
        string $amount,
        string $description,
        MerchantInfo $info,
        ?string $backref = null,
        ?string $orderNumber = null,
        ?string $mpay = null,
        ?string $language = null,
    ): array {
        $fields = $this->baseFields($trtype, $order, $amount, $description, $info, $backref, $orderNumber, $language);

        if ($mpay !== null) {
            if (! in_array($mpay, Mpay::ALL, true)) {
                throw new BoricaException('MPAY must be one of '.implode(', ', Mpay::ALL).', got "'.$mpay.'". See Mpay.');
            }

            $fields['MPAY'] = $mpay;
        }

        return $this->logged($this->signed($fields));
    }

    /**
     * The customer-present transaction that establishes a stored credential.
     *
     * MK_TOKEN asks for a token; MERCH_TRAN_STATE 'S' says save it. There is
     * no token to sign with yet, so the RFU slot stays a bare dash — the
     * gateway returns MERCH_TOKEN_ID in the callback.
     *
     * @return array<string, string>
     */
    public function initialTokenized(
        string $order,
        string $amount,
        string $description,
        MerchantInfo $info,
        ?string $backref = null,
        ?string $merchantReference = null,
        ?string $orderNumber = null,
        ?string $language = null,
    ): array {
        $fields = $this->baseFields(Trtype::SALE, $order, $amount, $description, $info, $backref, $orderNumber, $language);

        $fields['MK_TOKEN'] = 'MERCH';
        $fields['MERCH_TRAN_STATE'] = 'S';
        $fields['MERCH_RN_ID'] = $merchantReference ?? $this->merchantReference($order);

        return $this->logged($this->signed($fields));
    }

    // ── Server-to-server ─────────────────────────────────────────────────────

    /**
     * Charge a stored credential. No customer, no browser.
     *
     * The token goes into the signature length-prefixed. Signing this with the
     * bare dash that every other request uses is answered RC -17.
     *
     * @throws OutcomeUnknownException when the connection breaks: the customer
     *                                 may have been charged. Do not retry.
     */
    public function charge(
        #[SensitiveParameter] string $token,
        string $order,
        string $amount,
        string $description,
        ?MerchantInfo $info = null,
        ?string $merchantReference = null,
        ?string $orderNumber = null,
    ): Response {
        $this->required(['MERCH_TOKEN_ID' => $token]);

        $fields = $this->baseFields(Trtype::SALE, $order, $amount, $description, $info, null, $orderNumber);

        $fields['MERCH_TOKEN_ID'] = $token;
        $fields['MERCH_TRAN_STATE'] = 'M';
        $fields['MERCH_RN_ID'] = $merchantReference ?? $this->merchantReference($order);

        return $this->send($this->signed($fields, $token));
    }

    /**
     * Complete a pre-authorization.
     *
     * The amount may be lower than the one authorized — a shop that ships less
     * than was ordered captures less — but never higher.
     *
     * One attempt per authorization, within 30 days, and a failed one counts:
     * after it the customer has to authorize again.
     */
    public function complete(string $order, string $amount, string $rrn, string $internalReference, ?string $description = null, ?string $orderNumber = null): Response
    {
        return $this->send($this->signed(
            $this->managementFields(Trtype::COMPLETE, $order, $amount, $rrn, $internalReference, $description, $orderNumber)
        ));
    }

    /**
     * Release a pre-authorization. Must carry the full authorized amount.
     * One attempt, within 30 days, whether or not it succeeds.
     */
    public function reverse(string $order, string $amount, string $rrn, string $internalReference, #[SensitiveParameter] ?string $token = null, ?string $description = null, ?string $orderNumber = null): Response
    {
        return $this->send($this->signed(
            $this->managementFields(Trtype::REVERSAL, $order, $amount, $rrn, $internalReference, $description, $orderNumber),
            $token
        ));
    }

    /**
     * Refund a completed transaction, in full or in part. One attempt, within
     * 30 days, whether or not it succeeds; after that only the bank can.
     *
     * Note the absent token even when the original was tokenized: the
     * specification's Table 3 suggests otherwise, but the gateway rejects the
     * tokenized form here. Established by trying both.
     */
    public function refund(string $order, string $amount, string $rrn, string $internalReference, ?string $description = null, ?string $orderNumber = null): Response
    {
        return $this->send($this->signed(
            $this->managementFields(Trtype::REFUND, $order, $amount, $rrn, $internalReference, $description, $orderNumber)
        ));
    }

    /**
     * Ask what happened to a transaction.
     *
     * The one request signed over four fields with no RFU. Use it whenever a
     * callback did not arrive, and before cancelling anything on a negative
     * code or a duplicate. The gateway remembers 24 hours, no more.
     *
     * $originalTrtype is the type being asked about: SALE, PREAUTH, or REVERSAL
     * and REFUND to learn how one of those went. It has no default on purpose:
     * a pre-authorization asked about as a sale is answered -24, "not found",
     * and a paid order then reads as unpaid.
     */
    public function status(string $order, string $originalTrtype): Response
    {
        $this->validOrder($order);
        $this->required(['TERMINAL' => $this->config['terminal'], 'TRAN_TRTYPE' => $originalTrtype]);

        $fields = [
            'TERMINAL' => $this->config['terminal'],
            'TRTYPE' => Trtype::STATUS_CHECK,
            'ORDER' => $order,
            'TRAN_TRTYPE' => $originalTrtype,
            'NONCE' => $this->nonce(),
        ];

        return $this->send($this->signed($fields));
    }

    /** Withdraw a stored credential — when a subscription ends. */
    public function revokeToken(#[SensitiveParameter] string $token, string $order): Response
    {
        $this->validOrder($order);
        $this->required(['TERMINAL' => $this->config['terminal'], 'MERCH_TOKEN_ID' => $token]);

        $fields = [
            'TERMINAL' => $this->config['terminal'],
            'TRTYPE' => Trtype::TOKEN_REVOKE,
            'ORDER' => $order,
            'MERCH_TOKEN_ID' => $token,
            'TIMESTAMP' => $this->timestamp(),
            'NONCE' => $this->nonce(),
        ];

        return $this->send($this->signed($fields, $token));
    }

    // ── Incoming ─────────────────────────────────────────────────────────────

    /**
     * Verify a callback.
     *
     * Throws rather than returning unverified when the key cannot be read: an
     * unverifiable callback is an unauthenticated one, and a deployment that
     * has lost its public key must fail loudly rather than accept payments it
     * cannot check.
     *
     * A reply to another terminal is not verified either, however genuine its
     * signature: Borica signs for every merchant with the same key, so anyone
     * with a terminal of their own could pay themselves and post the result
     * here. Which payment it answers is still for you: [[Response::answers]].
     *
     * @param  array<string, mixed>  $data
     */
    public function response(array $data): Response
    {
        $response = $this->verified($data);
        $this->log?->record(Logs::CALLBACK, Redactor::fields($data), $response->isVerified());

        return $response;
    }

    /** @param  array<string, mixed>  $data */
    private function verified(array $data, bool $direct = false): Response
    {
        // Borica sends plain strings. ORDER[]=x is somebody else.
        $plain = array_filter($data, static fn ($v): bool => $v === null || is_scalar($v));
        $forged = count($plain) !== count($data);
        $data = $plain;

        $pSign = (string) ($data['P_SIGN'] ?? '');

        if ($forged || $pSign === '') {
            return new Response($data, false, $direct);
        }

        return new Response(
            $data,
            $this->signer->verify(SignatureBuilder::responseSource($data), $pSign) && $this->isOurs($data, $direct),
            $direct
        );
    }

    /**
     * A direct answer came over our own connection, and an early refusal may
     * leave TERMINAL out. A callback has no such excuse.
     *
     * @param  array<string, mixed>  $data
     */
    private function isOurs(array $data, bool $direct): bool
    {
        $terminal = (string) ($data['TERMINAL'] ?? '');

        return ($direct && $terminal === '') || $terminal === (string) $this->config['terminal'];
    }

    // ── Internals ────────────────────────────────────────────────────────────

    /** @return array<string, string> */
    private function baseFields(
        string $trtype,
        string $order,
        string $amount,
        string $description,
        ?MerchantInfo $info,
        ?string $backref = null,
        ?string $orderNumber = null,
        ?string $language = null,
    ): array {
        $this->validOrder($order);

        $fields = [
            'TERMINAL' => $this->config['terminal'],
            'TRTYPE' => $trtype,
            'AMOUNT' => $this->amount($amount),
            'CURRENCY' => $this->config['currency'],
            'ORDER' => $order,
            'DESC' => mb_substr(trim($description), 0, 50),
            'MERCHANT' => $this->config['merchant_id'],
            'MERCH_NAME' => $this->config['merchant_name'],
            'MERCH_URL' => $this->config['merchant_url'] ?? '',
            'EMAIL' => $this->config['email'] ?? '',
            'COUNTRY' => $this->config['country'] ?? '',
            'MERCH_GMT' => $this->utcOffset(),
            'LANG' => $this->language($language),
            'BACKREF' => $backref ?: ($this->config['backref_url'] ?? ''),
            'ADDENDUM' => 'AD,TD',
            'AD.CUST_BOR_ORDER_ID' => $this->statementReference($order, $orderNumber),
            // Generated at submit, never at render: the gateway allows fifteen
            // minutes of drift and a page left open blows past it (RC -20).
            'TIMESTAMP' => $this->timestamp(),
            'NONCE' => $this->nonce(),
        ];

        $this->required(array_intersect_key($fields, array_flip(['TERMINAL', 'CURRENCY', 'MERCHANT', 'MERCH_NAME', 'DESC'])));

        if ($info instanceof MerchantInfo) {
            $fields['M_INFO'] = $info->encode();
        }

        return array_filter($fields, static fn ($v): bool => $v !== '' && $v !== null);
    }

    /** @return array<string, string> */
    private function managementFields(
        string $trtype,
        string $order,
        string $amount,
        string $rrn,
        string $internalReference,
        ?string $description,
        ?string $orderNumber,
    ): array {
        $this->validOrder($order);

        $fields = [
            'TERMINAL' => $this->config['terminal'],
            'TRTYPE' => $trtype,
            'AMOUNT' => $this->amount($amount),
            'CURRENCY' => $this->config['currency'],
            'ORDER' => $order,
            'RRN' => $rrn,
            'INT_REF' => $internalReference,
            'DESC' => mb_substr(trim((string) $description) ?: 'Order '.$order, 0, 50),
            'MERCHANT' => $this->config['merchant_id'],
            'MERCH_NAME' => $this->config['merchant_name'],
            'ADDENDUM' => 'AD,TD',
            'AD.CUST_BOR_ORDER_ID' => $this->statementReference($order, $orderNumber),
            'TIMESTAMP' => $this->timestamp(),
            'NONCE' => $this->nonce(),
        ];

        // There is one attempt. Do not spend it on a request that must fail.
        $this->required(array_intersect_key($fields, array_flip(['TERMINAL', 'CURRENCY', 'MERCHANT', 'MERCH_NAME', 'RRN', 'INT_REF'])));

        return array_filter($fields, static fn ($v): bool => $v !== '' && $v !== null);
    }

    /**
     * @param  array<string, string>  $fields
     * @return array<string, string>
     */
    private function signed(#[SensitiveParameter] array $fields, #[SensitiveParameter] ?string $token = null): array
    {
        // Every request has an answer to verify. If Borica's key cannot be
        // read, find out now, while no money has moved: this throws then, and
        // is otherwise just an empty signature. The next key is
        // read too, so a wrong path shows today and not on the day of the switch.
        $this->signer->verify('-', '');

        $fields['P_SIGN'] = $this->signer->sign(
            SignatureBuilder::requestSource($fields, $token)
        );

        return $fields;
    }

    /** @param array<string, string> $fields */
    private function send(#[SensitiveParameter] array $fields): Response
    {
        if (! $this->http instanceof HttpClient) {
            throw new BoricaException(
                'No HTTP client configured; server-to-server calls are unavailable. '
                .'In Laravel this is wired by the service provider.'
            );
        }

        $url = (string) ($this->config['url'] ?? '');
        $this->required(['The gateway url' => $url]);
        $this->logged($fields);

        try {
            $body = $this->http->post($url, $fields);
            $data = ResponseParser::parse($body);
        } catch (Throwable $e) {
            throw $this->unknown('No answer from the gateway', $fields, $e);
        }

        try {
            $response = $this->verified($data, direct: true);
        } catch (Throwable $e) {
            $this->log?->record(Logs::RESPONSE, Redactor::fields($data), false);

            throw $this->unknown('The answer could not be verified', $fields, $e);
        }

        $this->log?->record(Logs::RESPONSE, Redactor::fields($data), $response->isVerified());

        // A status check may be repeated, so its caller can look and ask again.
        // An operation may not: "not successful" would read as "try again".
        if (! $response->isVerified() && $fields['TRTYPE'] !== Trtype::STATUS_CHECK) {
            throw $this->unknown(
                'What came back is not a verified answer (RC "'.$response->rc().'")',
                $fields,
                response: $response
            );
        }

        return $response;
    }

    /** @param array<string, string> $fields */
    private function unknown(string $what, #[SensitiveParameter] array $fields, ?Throwable $e = null, #[SensitiveParameter] ?Response $response = null): OutcomeUnknownException
    {
        $advice = $fields['TRTYPE'] === Trtype::TOKEN_REVOKE
            ? 'The token may still be active, and there is no status check for this: leave it to a person. '
            : 'It may have been carried out: ask for status, do not send it again. ';

        return new OutcomeUnknownException(
            $what.', TRTYPE '.$fields['TRTYPE'].', ORDER '.$fields['ORDER'].'. '
            .$advice.$e?->getMessage(),
            $e,
            $response
        );
    }

    /**
     * A request, kept redacted (the form the browser posts is logged when it is built).
     *
     * @param  array<string, string>  $fields
     * @return array<string, string>
     */
    private function logged(#[SensitiveParameter] array $fields): array
    {
        $this->log?->record(Logs::REQUEST, Redactor::fields($fields));

        return $fields;
    }

    /**
     * Two decimals, dot separator. RC -10 otherwise.
     *
     * More decimals are rounded, for schemas that store three. Anything that
     * is not a plain number is refused: a cast would turn "23,40" into 23.00
     * and "1 250.00" into 1.00, and the gateway would accept both.
     */
    private function amount(string $amount): string
    {
        if (preg_match('/^\d+(\.\d+)?$/D', $amount) !== 1) {
            throw new BoricaException('AMOUNT must be digits with a dot, like "23.40"; got "'.$amount.'".');
        }

        $rounded = number_format((float) $amount, 2, '.', '');

        // The gateway takes no zero, not even to register a card.
        if ($rounded === '0.00') {
            throw new BoricaException('AMOUNT must be more than zero, got "'.$amount.'".');
        }

        return $rounded;
    }

    private function validOrder(string $order): void
    {
        if (! OrderReference::isValid($order)) {
            throw new BoricaException(
                'ORDER must be exactly six digits, got "'.$order.'". '
                .'Use OrderReference::fromId() and plan the reverse lookup — see the README.'
            );
        }
    }

    /** @param array<string, mixed> $fields */
    private function required(#[SensitiveParameter] array $fields): void
    {
        foreach ($fields as $name => $value) {
            if (trim((string) $value) === '') {
                throw new BoricaException($name.' is mandatory and is empty. Nothing was sent.');
            }
        }
    }

    /**
     * What the bank statement shows: ORDER, then the shop's own number, which
     * is the only place the full one survives.
     */
    private function statementReference(string $order, ?string $orderNumber): string
    {
        if ($orderNumber === null || $orderNumber === '') {
            return $order;
        }

        if (preg_match('/^[\x20-\x3A\x3C-\x7E]{1,16}$/D', $orderNumber) !== 1) {
            throw new BoricaException(
                'The order number may have up to 16 digits, Latin letters and symbols, without ";"; got "'.$orderNumber.'".'
            );
        }

        return $order.$orderNumber;
    }

    /** UTC. Fifteen minutes of tolerance, per the interface document. */
    private function timestamp(): string
    {
        return gmdate('YmdHis');
    }

    /** "+02" or "+03". The shop's own zone, not PHP's: Laravel runs in UTC. */
    private function utcOffset(): string
    {
        $name = (string) ($this->config['timezone'] ?? '') ?: 'Europe/Sofia';

        try {
            $zone = new DateTimeZone($name);
        } catch (Throwable $e) {
            throw new BoricaException('Unknown time zone "'.$name.'". Use a name like "Europe/Sofia".', 0, $e);
        }

        return substr((new DateTimeImmutable('now', $zone))->format('O'), 0, 3);
    }

    /** The language of the bank's page. BG when left out. */
    private function language(?string $language): ?string
    {
        if ($language === null) {
            return null;
        }

        $language = strtoupper($language);

        if (! in_array($language, ['BG', 'EN'], true)) {
            throw new BoricaException('LANG must be BG or EN, got "'.$language.'".');
        }

        return $language;
    }

    private function nonce(): string
    {
        return strtoupper(bin2hex(random_bytes(16)));
    }

    /** 16 characters, per the field definition. */
    private function merchantReference(string $order): string
    {
        return substr(str_pad($order.date('ymdHis'), 16, '0'), 0, 16);
    }
}
