<?php

declare(strict_types=1);

namespace IvoWmg\Borica;

/**
 * RC values, taken from the official code list (P-OM-41).
 *
 * Two distinct families arrive in the same field. Negative codes come from the
 * gateway and describe the request; two-digit codes come from the issuer
 * through the acquirer and describe the card. "00" is the only success.
 *
 * The classification below matters more than the text. A code that means
 * "still running" answered as a decline cancels an order whose authorization
 * then succeeds a minute later, leaving money held against a cancelled order —
 * the single most damaging mistake available in this protocol.
 */
final class ResponseCode
{
    public const SUCCESS = '00';

    /**
     * Nothing has been decided yet. Not a decline: cancelling on one of these
     * strands an authorization that is still coming.
     *
     * -31, -33 and -40 say so plainly. -39, "request for approval of
     * cardholder", is missing from the main code list and appears only in the
     * status table (Table 4), beside those three.
     *
     * -24 is here on evidence rather than on the specification, which calls it
     * "transaction context data mismatch" and lists a wrong currency or an
     * age over 24 hours. Neither matches what production shows: it arrives one
     * to three minutes after the order, with the same empty placeholders the
     * gateway uses when it holds no transaction at all (CURRENCY=USD,
     * AMOUNT blank, empty STATUSMSG). It means "I do not have this yet".
     *
     * Across 131 orders that saw -24, seven went on to pay successfully. A
     * system that cancels on -24 would have taken their money and cancelled
     * their orders.
     */
    public const IN_PROGRESS = ['-24', '-31', '-33', '-39', '-40'];

    /**
     * The gateway says this transaction already ran. It may well have
     * succeeded: never cancel on this code alone, ask for status first.
     */
    public const DUPLICATE = ['-21', '-32'];

    /** For the shopper, while nobody knows yet. */
    public const CHECKING_MESSAGE = 'We are checking your payment. Please do not pay again.';

    /** @var array<string, string> */
    private const DESCRIPTIONS = [
        '00' => 'Approved',
        '-1' => 'A mandatory request field is not filled in',
        '-2' => 'CGI request validation failed',
        '-3' => 'Acquirer host does not respond, or bad response template',
        '-4' => 'No connection to the acquirer host',
        '-5' => 'Acquirer host connection failed during processing',
        '-6' => 'e-Gateway configuration error',
        '-7' => 'Acquirer host response is invalid',
        '-10' => 'Error in the AMOUNT field',
        '-11' => 'Error in the CURRENCY field',
        '-12' => 'Error in the MERCHANT field',
        '-13' => 'Unexpected referrer IP address',
        '-15' => 'Error in the RRN field',
        '-16' => 'Another transaction is running on this terminal',
        '-17' => 'Terminal denied access to e-Gateway (typically a P_SIGN failure)',
        '-19' => 'Authentication failed — the cardholder did not pass 3DS',
        '-20' => 'Expired transaction — the payment page was abandoned',
        '-21' => 'The transaction has already been executed',
        '-22' => 'Transaction contains invalid authentication information',
        '-23' => 'Invalid transaction context',
        '-24' => 'The gateway holds no such transaction (yet)',
        '-25' => 'Confirmation cancelled by the cardholder',
        '-26' => 'Invalid action BIN',
        '-27' => 'Invalid merchant name',
        '-28' => 'Invalid incoming addendum',
        '-29' => 'Invalid or duplicate authentication reference',
        '-30' => 'Transaction declined as fraud',
        '-31' => 'Transaction already in progress',
        '-32' => 'Duplicate declined transaction',
        '-33' => 'Cardholder authentication in progress',
        '-39' => 'Waiting for the cardholder to confirm',
        '-40' => 'Client side transaction form in progress',
        '-48' => 'System error at the gateway',
        '65' => 'Soft decline (Mastercard) — the issuer requires strong authentication',
        '1A' => 'Soft decline (Visa) — the issuer requires strong authentication',
    ];

    /**
     * Codes that may describe the status request itself rather than the
     * transaction it asked about. They never settle anything, however late:
     * a broken signature on the status check must not cancel a paid order.
     */
    private const ABOUT_THE_REQUEST = ['-1', '-2', '-3', '-4', '-5', '-6', '-7', '-13', '-16', '-17', '-48'];

    /**
     * Refusals that leave a server-to-server operation in doubt: the link to
     * the acquirer broke midway, or (-17) another request with the same ORDER
     * may be running. Sending again on one of these can charge twice.
     */
    private const DIRECT_IN_DOUBT = ['-3', '-4', '-5', '-6', '-7', '-17', '-48'];

    /**
     * GUARDTIME is fifteen minutes; the specification adds one as a buffer.
     * Until then a negative code can still turn into a payment: the customer
     * presses Back, the gateway reports an error, and they go on and confirm.
     */
    public const SETTLED_AFTER_SECONDS = 960;

    /** The gateway keeps transactions for 24 hours. Later, "not found" means "forgotten". */
    public const STATUS_WINDOW_SECONDS = 86400;

    /**
     * ACTION, from Table 2 of P-OM-41. 6 and 8 are listed in v5.0 only.
     *
     *   0   approved
     *   1   duplicate transaction
     *   2   declined, by the issuer (RC 05, 51, 54, 57, 61, 62) or expired (-20)
     *   3   processing error — gateway or 3DS refused it
     *   6   duplicate of a declined transaction
     *   7   duplicate, authentication failed
     *   8   duplicate, no response
     *   21  soft decline; the gateway retries with strong authentication itself
     */
    public const ACTION_APPROVED = '0';

    public const ACTION_DUPLICATE = '1';

    public const ACTION_DECLINED = '2';

    public const ACTION_FAILED = '3';

    public const ACTION_DUPLICATE_NO_RESPONSE = '8';

    public const ACTION_SOFT_DECLINE = '21';

    /** The RC beside one of these is not the last word on the transaction. */
    public const ACTION_UNDECIDED = [
        self::ACTION_DUPLICATE,
        self::ACTION_DUPLICATE_NO_RESPONSE,
        self::ACTION_SOFT_DECLINE,
    ];

    public static function isSuccess(string $rc): bool
    {
        return $rc === self::SUCCESS;
    }

    public static function isInProgress(string $rc): bool
    {
        return in_array($rc, self::IN_PROGRESS, true);
    }

    public static function isDuplicate(string $rc): bool
    {
        return in_array($rc, self::DUPLICATE, true);
    }

    /**
     * A definitive refusal: the issuer said no. Only these may cancel an order
     * on the spot.
     *
     * Negative codes are not here, -19 and -25 included: within GUARDTIME they
     * can still change. See [[isSettledFailure]].
     */
    public static function isFinalFailure(string $rc): bool
    {
        return self::isIssuerCode($rc);
    }

    /**
     * Whether this RC, answered directly to a server-to-server operation, is
     * its final refusal. There is no browser and no customer to press Back, so
     * GUARDTIME does not apply: "-20 Invalid amount" on a completion is over.
     */
    public static function isDirectRefusal(string $rc): bool
    {
        if (self::isFinalFailure($rc)) {
            return true;
        }

        return preg_match('/^-\d+$/', $rc) === 1
            && ! self::isInProgress($rc)
            && ! self::isDuplicate($rc)
            && ! in_array($rc, self::DIRECT_IN_DOUBT, true);
    }

    /**
     * Whether this RC, read from a status check, closes the transaction as
     * unpaid. $age is the seconds since the ORIGINAL request was submitted.
     */
    public static function isSettledFailure(string $rc, int $age): bool
    {
        if (self::isFinalFailure($rc)) {
            return true;
        }

        return $age > self::SETTLED_AFTER_SECONDS
            && $age < self::STATUS_WINDOW_SECONDS
            && preg_match('/^-\d+$/', $rc) === 1
            && ! self::isDuplicate($rc)
            && ! in_array($rc, self::ABOUT_THE_REQUEST, true);
    }

    /** True when the code came from the issuer rather than the gateway. Two characters, not always digits: "1A", "N7", "R0". */
    public static function isIssuerCode(string $rc): bool
    {
        return $rc !== self::SUCCESS && preg_match('/^[0-9A-Z]{2}$/', $rc) === 1;
    }

    /**
     * What to tell the shopper.
     *
     * [[describe]] is for an operator reading a failed payment; nobody buying
     * groceries can act on "error in the RRN field". These are deliberately
     * vaguer, and never contradict the technical text.
     *
     * The distinction matters most on the in-progress codes: a shop that runs
     * [[describe]] through to the storefront tells a customer whose bank is
     * still deciding that their payment was refused, and they go and pay
     * somewhere else while the authorization lands.
     *
     * English only. Wrap the return value in your own translator — the strings
     * are stable and short on purpose.
     */
    public static function customerMessage(string $rc): string
    {
        return match (true) {
            self::isSuccess($rc) => 'Payment approved.',
            self::isInProgress($rc) => 'The payment is still being processed. Please wait a moment.',
            self::isDuplicate($rc) => self::CHECKING_MESSAGE,
            $rc === '-19', $rc === '65', $rc === '1A' => 'Your bank could not confirm the payment. Please try again.',
            $rc === '-20' => 'The payment session expired. Please try again.',
            $rc === '-25' => 'The payment was cancelled.',
            $rc === '-10', $rc === '13' => 'Invalid amount.',
            $rc === '14' => 'Invalid card number.',
            $rc === '04', $rc === '62' => 'The card is blocked. Please contact your bank.',
            $rc === '51' => 'Insufficient funds on the card.',
            $rc === '54' => 'The card has expired.',
            $rc === '57' => 'This transaction is not allowed for this card.',
            $rc === '61' => 'The daily card limit has been exceeded.',
            $rc === '91' => 'The card issuer is unavailable. Please try again later.',
            self::isIssuerCode($rc) => 'The payment was declined. Please contact your bank.',
            default => 'Payment failed. Please try again.',
        };
    }

    public static function describe(string $rc): string
    {
        if (isset(self::DESCRIPTIONS[$rc])) {
            return self::DESCRIPTIONS[$rc];
        }

        if (self::isIssuerCode($rc)) {
            return 'Declined by the card issuer (code '.$rc.')';
        }

        return 'Unknown response code '.$rc;
    }

    /** @return array<string, string> */
    public static function all(): array
    {
        return self::DESCRIPTIONS;
    }
}
