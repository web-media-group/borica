<?php

declare(strict_types=1);

namespace IvoWmg\Borica\Responses;

use IvoWmg\Borica\Logging\Redactor;
use IvoWmg\Borica\ResponseCode;
use IvoWmg\Borica\Trtype;

/**
 * A gateway reply — from a callback POST or a server-to-server call.
 *
 * Deliberately does not decide what should happen to an order. Success here
 * means "the gateway approved this transaction", which is not the same as
 * "authorize the order": that also needs the amount to match what was asked
 * for, and only the caller knows what that was. See [[matches]].
 */
final class Response
{
    /**
     * @param  array<string, mixed>  $data
     * @param  bool  $direct  The answer to a server-to-server call, not a callback.
     */
    public function __construct(
        private readonly array $data,
        private readonly bool $verified,
        private readonly bool $direct = false,
    ) {}

    /** Whether P_SIGN checked out. Nothing below means anything without this. */
    public function isVerified(): bool
    {
        return $this->verified;
    }

    /**
     * Approved.
     *
     * ACTION 0 and RC 00, both. ACTION 1 beside RC 00 is a duplicate: neither
     * a success nor a failure until a status check says which — see
     * [[needsStatusCheck]].
     */
    public function isSuccess(): bool
    {
        return $this->verified
            && $this->action() === ResponseCode::ACTION_APPROVED
            && ResponseCode::isSuccess($this->rc());
    }

    /** The customer is still at their bank. Nothing may be cancelled. */
    public function isInProgress(): bool
    {
        return ResponseCode::isInProgress($this->rc());
    }

    /** The gateway says this already ran; ask for status before deciding. */
    public function isDuplicate(): bool
    {
        return $this->action() === ResponseCode::ACTION_DUPLICATE
            || ResponseCode::isDuplicate($this->rc());
    }

    /**
     * A refusal which will not change. Safe to act on.
     *
     * On a callback only the issuer's codes qualify. Negative ones do not,
     * "authentication failed" included: the customer can still go back and
     * pay. Those need [[needsStatusCheck]].
     *
     * On the direct answer to a completion, reversal, refund or token charge
     * nobody can go back, so most negative codes are final too.
     */
    public function isFinalFailure(): bool
    {
        return $this->verified
            && ! in_array($this->action(), ResponseCode::ACTION_UNDECIDED, true)
            && ($this->direct && $this->get('TRTYPE') !== Trtype::STATUS_CHECK
                ? ResponseCode::isDirectRefusal($this->rc())
                : ResponseCode::isFinalFailure($this->rc()));
    }

    /**
     * Neither done nor refused for good: ask TRTYPE 90, no earlier than sixteen
     * minutes after the original request, and decide with [[isSettledFailure]].
     *
     * The 24 hours the gateway remembers count from the operation itself, so a
     * refund on day five is looked up as a refund, not as the original sale.
     */
    public function needsStatusCheck(): bool
    {
        return ! $this->isSuccess() && ! $this->isFinalFailure();
    }

    /**
     * Whether this answer to a status check closes the transaction as unpaid.
     *
     * Always false for anything but a status check: a callback carries the
     * result as it was, not as it ended. Also false once 24 hours have passed,
     * when the gateway no longer remembers and "not found" proves nothing.
     *
     * Ask with the right TRAN_TRTYPE. A pre-authorization looked up as a sale
     * is "not found" too, and would be read here as unpaid.
     *
     * @param  int  $age  Seconds since the ORIGINAL request was submitted.
     */
    public function isSettledFailure(int $age): bool
    {
        return $this->verified
            && $this->get('TRTYPE') === Trtype::STATUS_CHECK
            && ! in_array($this->action(), [
                ResponseCode::ACTION_DUPLICATE,
                ResponseCode::ACTION_DUPLICATE_NO_RESPONSE,
            ], true)
            && ($this->action() !== ResponseCode::ACTION_SOFT_DECLINE || $age > ResponseCode::SETTLED_AFTER_SECONDS)
            && ResponseCode::isSettledFailure($this->rc(), $age);
    }

    /**
     * Whether this reply concerns the amount and currency that were requested.
     *
     * A valid signature proves the message came from Borica, not that it is
     * about this order for this sum. Without this check a genuinely signed
     * response for 1.00 would authorize an order of 100.00.
     *
     * Compared to 2 decimals: the gateway works to 2 and a schema storing 3
     * otherwise produces false mismatches such as 40.674 against 40.670.
     */
    public function matches(string|float $amount, string $currency): bool
    {
        // "10,50" would be read as 10.
        if (! is_numeric($amount) || ! is_numeric($this->amount())) {
            return false;
        }

        return number_format((float) $this->amount(), 2, '.', '')
            === number_format((float) $amount, 2, '.', '')
            && strcasecmp($this->currency(), $currency) === 0;
    }

    /**
     * Whether this callback answers that very request.
     *
     * Pass the fields [[Borica::registration]] returned, as you stored them:
     * TERMINAL, TRTYPE, ORDER, NONCE, AMOUNT, CURRENCY. The signature proves
     * who sent the reply, and ORDER repeats; the NONCE is what ties it to one
     * attempt. False if any of them was not stored.
     *
     * The sum is compared on a success only. A refusal moves no money, may
     * come without one, and still has to reach the payment it refuses.
     *
     * For callbacks. An answer to a status check has a TRTYPE and a NONCE of
     * its own: use [[matches]] there.
     *
     * @param  array<string, mixed>  $request
     */
    public function answers(array $request): bool
    {
        foreach (['TERMINAL', 'TRTYPE', 'ORDER', 'NONCE'] as $field) {
            $sent = (string) ($request[$field] ?? '');

            if ($sent === '' || strcasecmp($sent, (string) $this->get($field)) !== 0) {
                return false;
            }
        }

        return $this->verified
            && (! $this->isSuccess()
                || $this->matches((string) ($request['AMOUNT'] ?? ''), (string) ($request['CURRENCY'] ?? '')));
    }

    public function terminal(): string
    {
        return (string) ($this->data['TERMINAL'] ?? '');
    }

    public function action(): string
    {
        return (string) ($this->data['ACTION'] ?? '');
    }

    public function rc(): string
    {
        return (string) ($this->data['RC'] ?? '');
    }

    public function message(): string
    {
        return ResponseCode::describe($this->rc());
    }

    /**
     * What to tell the shopper. Prefer it to [[ResponseCode::customerMessage]]:
     * the RC alone calls a duplicate "approved" when ACTION says otherwise.
     */
    public function customerMessage(): string
    {
        $undecided = ! $this->verified
            || $this->isDuplicate()
            || (ResponseCode::isSuccess($this->rc()) && ! $this->isSuccess());

        return $undecided ? ResponseCode::CHECKING_MESSAGE : ResponseCode::customerMessage($this->rc());
    }

    public function order(): string
    {
        return (string) ($this->data['ORDER'] ?? '');
    }

    public function amount(): string
    {
        return (string) ($this->data['AMOUNT'] ?? '');
    }

    public function currency(): string
    {
        return (string) ($this->data['CURRENCY'] ?? '');
    }

    /** Retrieval reference number — the handle for completing or refunding. */
    public function rrn(): ?string
    {
        return $this->data['RRN'] ?? null;
    }

    public function internalReference(): ?string
    {
        return $this->data['INT_REF'] ?? null;
    }

    public function approval(): ?string
    {
        return $this->data['APPROVAL'] ?? null;
    }

    /**
     * A message from the card issuer to the cardholder.
     *
     * The specification obliges the merchant to show it. It is outside text:
     * escape it like any other.
     */
    public function cardholderInfo(): ?string
    {
        $info = trim((string) ($this->data['CARDHOLDERINFO'] ?? ''));

        return $info === '' ? null : $info;
    }

    /** Present once tokenization is in play. Store it encrypted. */
    public function token(): ?string
    {
        $token = $this->data['MERCH_TOKEN_ID'] ?? null;

        return ($token === null || $token === '' || $token === '-') ? null : (string) $token;
    }

    /**
     * What of the reply may reach a log: the same allow-list as `borica_logs`.
     *
     * @return array<string, mixed>
     */
    public function loggable(): array
    {
        return Redactor::fields($this->data);
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        return $this->data;
    }

    public function get(string $field): mixed
    {
        return $this->data[$field] ?? null;
    }
}
