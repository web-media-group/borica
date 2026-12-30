# Borica

Borica APGW (EMV 3DS) card payments for PHP and Laravel — and, more usefully,
a written record of the failures the specification does not warn about.

Two production integrations reached the same conclusions independently, one a
shop on pre-authorization, one a subscription service on tokenized recurring
payments. The signed strings are tested against the specification (P-OM-41
v7.0): the request example byte for byte, the response example except for its
final dash, which the document omits there and requires in Table 10.

The repository holds three things:

| | | |
|---|---|---|
| **package** | `src/`, `config/`, `database/` | the code |
| **skill** | `skill/` | the same knowledge for an AI assistant |
| **this file** | | how to use either |

---

## Install

```bash
composer require ivo-wmg/borica
```

Laravel discovers the provider. Publish the config and the log table:

```bash
php artisan vendor:publish --tag=borica-config
php artisan vendor:publish --tag=borica-migrations
php artisan migrate
```

Every exchange then goes to `borica_logs` (`BORICA_LOG_DATABASE=false` turns it
off): the form for the bank when it is built, each server-to-server request and
answer, each callback with whether its signature verified. Only an allow-list
of fields is kept (`Logging\Redactor`): never the card number (the masked one
keeps its last four digits), the token (kept as `[present]`), the signature or
`M_INFO`. Keep a year of it for reconciliation; schedule
`php artisan borica:prune-logs` (default: rows older than 400 days).

Outside Laravel, pass your own `Logging\Logs` as the fourth argument of `Borica`.

```env
BORICA_TERMINAL=
BORICA_MERCHANT_ID=
BORICA_URL=https://3dsgate-dev.borica.bg/cgi-bin/cgi_link
BORICA_BACKREF_URL=https://example.com/payment/borica/callback
BORICA_PRIVATE_KEY=/absolute/path/outside/the/web/root/terminal.key
BORICA_PUBLIC_KEY=/absolute/path/outside/the/web/root/apgw.cer
BORICA_PRIVATE_KEY_PASSWORD=
```

Keys belong outside the repository and outside the web root. The public key is
Borica's, used to verify their callbacks; the private key is yours, used to
sign your requests.

Take the `.cer` from Borica's pack, not the `.pem`: the one in the 2029 packs
is UTF-16 and openssl cannot read it. Their key expires (test and live on
24.08.2029) and verification stops when it is replaced. When Borica announces
the next one, put it in `BORICA_PUBLIC_KEY_NEXT`: both are accepted, so nothing
stops on the day. If you published the config before, add `public_key_next`.

---

## The part worth reading

`P_SIGN` is RSA-SHA256 over a string where each field is its **byte length**
followed by its value, and an empty field is a **bare `-`**:

```
8V18000011141.003BGN6113920142020101308393232D41AAAFC7F8119A3BB7C4868E0B256F9-
│└─TERMINAL─┘│││└AMOUNT│└CUR┘│└ORDER┘ │└──TIMESTAMP─┘ │└─────────NONCE────────┘│
8            1 1 4      3     6        14              32                       └─ RFU
```

That final `-` is the RFU slot. **On a merchant-initiated transaction it holds
`MERCH_TOKEN_ID` instead, length-prefixed.** Signing an MIT with the bare dash
that works everywhere else returns RC -17 — "terminal denied access" — which
reads as a certificate problem and is not one.

```php
use IvoWmg\Borica\Signature\SignatureBuilder;

SignatureBuilder::requestSource($data);          // one-off, or the initial CIT
SignatureBuilder::requestSource($data, $token);  // every subsequent MIT
SignatureBuilder::responseSource($post);         // reads the token back out
```

---

## Usage

### A one-off payment

```php
use IvoWmg\Borica\Facades\Borica;
use IvoWmg\Borica\OrderReference;
use IvoWmg\Borica\MerchantInfo;
use IvoWmg\Borica\Trtype;

// One row per ATTEMPT, not per order: ORDER must be unique for 24 hours.
$payment = $order->payments()->create();

$fields = Borica::registration(
    trtype: Trtype::PREAUTH,                       // or Trtype::SALE
    order: OrderReference::fromId($payment->id),
    amount: '25.00',
    description: 'Order '.$order->number,
    info: new MerchantInfo(
        email: $order->email,
        cardholderName: $order->customer_name,     // transliterated for you
        billingAddress: $order->address,
    ),
    orderNumber: $order->number,                   // optional, for the bank statement
);

$payment->update([
    'borica_order' => $fields['ORDER'],
    'borica_nonce' => $fields['NONCE'],
    'borica_request' => Arr::only($fields, ['TERMINAL', 'TRTYPE', 'ORDER', 'NONCE', 'AMOUNT', 'CURRENCY']),
]);
```

A customer who fails and tries again needs a new ORDER. With the same one the
gateway may call it a duplicate, and a status check cannot say which attempt it
is about. If anything else pays through the terminal (gift cards,
subscriptions), give it a row in the same table, or the numbers collide.

`amount` is digits with a dot. `"23,40"` throws; it is not guessed at.

`orderNumber` is added after the six digits in `AD.CUST_BOR_ORDER_ID` and
reaches the bank statement: order 2000035 with ORDER `000035` shows there as
`0000352000035`. Up to 16 digits, Latin letters and symbols, no `;`. Complete,
reverse, refund and charge take it too.

`language: 'EN'` shows the bank's page in English; it is Bulgarian otherwise.

`info` is required: the gateway wants a name and an e-mail since v5.0 of the
specification and an address since v7.0. The package does not reject blank
values; `$info->missing()` names what is absent, so check it at checkout. A
phone can replace the e-mail (an e-mail that is not plain Latin is left out, not
transliterated into somebody else's): `(new MerchantInfo(null, $name, $address))->withPhone('359', '893999888')`.

`$fields` is an array to POST to the gateway from an auto-submitting form. The
browser goes to the bank; your callback hears the result.

### Google Pay and Apple Pay

Without any setting the bank's page shows whatever is enabled for your
terminal, wallets included; the bank enables them. To choose, pass `mpay` to
`registration()`:

| | |
|---|---|
| `Mpay::CARD_ONLY` | the card form, no wallets |
| `Mpay::WALLETS_ONLY` | wallets, no card form |
| `Mpay::GOOGLE_PAY` | only Google Pay, for a button on your own checkout |
| `Mpay::APPLE_PAY` | only Apple Pay, likewise |

The meanings are from Borica's wallet appendix, P-OM-41-3 v1.0. With Apple Pay
on a desktop the page shows a QR code to scan with an iPhone (iOS 18 or later),
so the button is useful there too. The appendix does not say whether wallets
work with a pre-authorization or with tokens: ask the bank. Not tried against
the gateway yet.

### The callback

```php
public function callback(Request $request)
{
    $response = Borica::response($request->post());   // throws if the key cannot be read

    if (! $response->isVerified()) {
        abort(400);                                   // not Borica, or not your terminal
    }

    // ORDER repeats after a million payments; the NONCE does not.
    $payment = Payment::where('borica_order', $response->order())
        ->where('borica_nonce', $response->get('NONCE'))
        ->first();

    if (! $payment || ! $response->answers($payment->borica_request)) {
        report(new RuntimeException('Borica callback for no payment of ours, ORDER '.$response->order()));

        return redirect()->route('checkout.pending');
    }

    ProcessBoricaCallback::dispatch($payment->id, $response);

    return redirect()->route(match (true) {
        $response->isSuccess() => 'checkout.success',
        $response->isFinalFailure() => 'checkout.failed',
        default => 'checkout.pending',                // not refused: see below
    });
}
```

Verify, match, dispatch, redirect. Nothing else belongs here — see below.

- **Match it to the payment.** Borica signs for every merchant with one key.
  `response()` refuses a reply to another terminal; `answers()` checks that this
  one is about that very attempt, for that sum.
- **Give the job the `$response`,** not the POST: it is verified already, and a
  second `Borica::response()` writes a second row in `borica_logs`.
- **Make the job `ShouldBeEncrypted`.** With tokens in play the reply carries
  `MERCH_TOKEN_ID` in clear text, and the queue would store it.
- **Exclude the route from CSRF.** The POST comes from the bank's page and has
  no token of yours: in Laravel, `validateCsrfTokens(except: [...])`.
- **Do not rely on the session here.** With `SameSite=Lax` the browser does not
  send the cookie on a POST from another site, so the customer looks logged out.
  The redirect after it is a GET and has the session again.
- **Throttle the route.** Anyone can post to it, and every attempt is a row in
  `borica_logs`.

### Telling the customer what happened

```php
use IvoWmg\Borica\ResponseCode;

ResponseCode::describe($response->rc());          // for your admin screen
$response->customerMessage();                     // for the shopper
```

Keep them apart. Nobody buying groceries can act on "error in the RRN field",
and a shop that shows the technical text to a customer whose bank is still
deciding tells them they were refused — so they pay somewhere else while the
authorization lands.

If `$response->cardholderInfo()` is not null, it is a message from the card
issuer and the specification obliges you to show it to the customer. Escape it.

### Finding out how a payment ended

Two things make the callback alone unreliable. **It may never come**: a customer
who closes the browser leaves you with nothing. And **a negative code is not
final**: the customer presses Back, the gateway reports an error, and they go on
and pay. Cancel at once only on `isFinalFailure()`.

So ask about every pending payment on a schedule, whether or not anything came
back:

```php
// routes/console.php
Schedule::call(function () {
    Payment::where('status', 'pending')
        ->where('created_at', '<', now()->subMinutes(17))
        ->oldest('updated_at')                         // touched below, so all get their turn
        ->limit(20)                                    // each may wait 60 seconds
        ->get()
        ->each(function (Payment $payment) {
            try {
                $payment->touch();
                settle($payment);
            } catch (Throwable $e) {
                report($e);                            // one broken payment must not stop the rest
            }
        });
})->name('borica-settle')->everyTenMinutes()->withoutOverlapping(30);
```

```php
function settle(Payment $payment): void
{
    $request = $payment->borica_request;

    if (! $request) {
        $payment->markFailed();                        // registration() threw: never got to the bank
        return;
    }

    $age = now()->getTimestamp() - $payment->created_at->getTimestamp();

    if ($age > 23 * 3600) {
        $payment->markForReview();                     // a person, and the Merchant Portal
        return;
    }

    // With the TRTYPE the payment was started with, or it is "not found".
    // If this throws, the next run asks again.
    $status = Borica::status($request['ORDER'], $request['TRTYPE']);

    if ($status->isSuccess()) {
        $status->matches($request['AMOUNT'], $request['CURRENCY'])
            ? $payment->markPaid($status)              // the same code the callback uses
            : $payment->markForReview();
    } elseif ($status->isSettledFailure($age)) {
        $payment->markFailed($status);
    }
}
```

The gateway forgets a transaction after 24 hours; an answer after that proves
nothing. A schedule is safer here than a job that queues its successor: one
crash ends such a chain and the payment hangs, and with `QUEUE_CONNECTION=sync`,
which ignores delays, it calls itself without end.

Give `withoutOverlapping()` its minutes. The default lock lasts 24 hours, and a
process that was killed leaves it behind: nothing would be asked until the
gateway has forgotten everything.

Twenty payments every ten minutes is 120 checks an hour. A shop that leaves more
than that pending can raise the limit, and then the lock with it: it has to
outlast the worst case, a minute for each payment (`limit(50)` needs
`withoutOverlapping(60)`).

### When the same order is paid twice

A customer who is told "try again" after `-19` starts a second attempt, and the
first can still succeed for sixteen minutes. Every attempt has its own ORDER, so
the gateway will not stop the second one. Expect it in `markPaid()`:

```php
DB::transaction(function () use ($payment, $response) {
    $order = Order::lockForUpdate()->find($payment->order_id);

    // Only from here. The customer keeps the signed reply and can post it again
    // after a refund: "paid", "refunded" and "returning" must not come back.
    if (! in_array($payment->fresh()->status, ['pending', 'failed', 'review'], true)) {
        return;
    }

    $payment->update(['status' => 'paid', 'rrn' => $response->rrn(), 'int_ref' => $response->internalReference()]);

    // Paid by another attempt, or cancelled and its stock released meanwhile.
    if ($order->paid_payment_id !== null || $order->status === 'cancelled') {
        ReturnExtraPayment::dispatch($payment->id)->afterCommit();   // and tell a person
        return;
    }

    $order->update(['paid_payment_id' => $payment->id]);
});
```

`ReturnExtraPayment` calls `reverse()` for a pre-authorization and `refund()`
for a sale, for the full sum. Each has one attempt, so if it fails or the
outcome is unknown, a person has to finish it. `afterCommit()` matters: without
it a fast worker starts before `rrn` and `int_ref` are saved.

### Completing and reversing a pre-authorization

```php
// $ref is the six-digit ORDER; $rrn and $intRef come from the original response.
Borica::complete($ref, '23.40', $rrn, $intRef);  // may be less than authorized, never more
Borica::reverse($ref, '25.00', $rrn, $intRef);   // must be the full authorized amount
Borica::refund($ref, '10.00', $rrn, $intRef);    // against a completed transaction
Borica::status($ref, Trtype::REFUND);            // how that refund went
```

Each of the three can be attempted **once** per transaction, within 30 days,
and a failed attempt counts. When the connection drops, ask for status; do not
send it again. On these direct answers `isFinalFailure()` is true for most
negative codes as well: nobody can press Back. Broken connections, `-17`,
duplicates and in-progress codes still need a status check, with the type of
the operation (`Trtype::REFUND`), not of the original payment.

**A broken connection, a 502 page, an empty reply or one with a wrong signature
throws `OutcomeUnknownException`: the money may have moved.** So a `Response`
from an operation is always verified, and `isSuccess() === false` really means
it did not happen or needs a status check. Any other `BoricaException` means
nothing was sent. `status()` itself returns an unverified `Response` instead,
since asking again is safe.

Catch the exception, record it, ask `status()`. Only `revokeToken()` has no
status check: the token may still be active, so that one is for a person. A queued job that charges a token
must not retry by itself (`public $tries = 1`), least of all with a new ORDER:
that is how a customer gets charged twice.

### Recurring payments

```php
// 1. Customer present. The callback returns MERCH_TOKEN_ID — store it encrypted.
$fields = Borica::initialTokenized(order: $ref, amount: '0.01', description: 'Trial', info: $info);

// 2. No customer. Server to server, as often as you like.
$result = Borica::charge(token: $subscription->token, order: $ref, amount: '19.99', description: 'Subscription');

// 3. When they cancel.
Borica::revokeToken($subscription->token, order: $ref);
```

P-OM-41 does not describe tokens; they have an appendix of their own, which the
bank supplies on request. The signature is confirmed: Borica's resources page
(https://3dsgate-dev.borica.bg/) lists `MERCH_TOKEN_ID` in the last slot for
every type except the status request. The rest here comes from production.

---

## Rules the package cannot enforce for you

1. **Verify every callback, and fail closed.** A missing public key is an
   error, never a skipped check.
2. **A valid signature proves the sender, not the payment.** Check it with
   `answers()` against the request you stored.
3. **Return from the callback immediately.** Do the work in a queued job.
   Anything slow here times out and Borica retries, giving you the payment
   twice.
4. **Never cancel on a negative code straight away.** `-31`, `-33`, `-39`,
   `-40` mean the customer is still at their bank, and even `-19` can turn into
   a payment for sixteen minutes. Ask for status after that.
5. **Never downgrade a successful authorization.** Late duplicate declines
   arrive.
6. **Make every write idempotent.** Callbacks repeat.
7. **`ORDER` is six digits.** Plan the reverse lookup before you need it.
8. **Never log the POST body.** It can carry a PAN.

`skill/reference/traps.md` explains what each of these costs when ignored.

---

## The skill

`skill/` is a [Claude Code skill](https://docs.claude.com/en/docs/claude-code/skills)
holding the same knowledge in a form an AI assistant will pick up on its own
when it sees Borica work.

**Use it in one project:**

```bash
git clone https://github.com/ivo-wmg/borica.git /tmp/borica
cp -r /tmp/borica/skill ~/your-project/.claude/skills/borica
```

**Use it everywhere:**

```bash
cp -r /tmp/borica/skill ~/.claude/skills/borica
```

The assistant loads it by its description when a task mentions Borica, APGW,
`P_SIGN`, `MAC_GENERAL`, `TRTYPE` or `MERCH_TOKEN_ID`. Nothing needs invoking
by hand.

**With another tool.** The files are plain Markdown with no Claude-specific
syntax beyond the frontmatter. Point any assistant that reads files at
`skill/SKILL.md` and it will work — for Cursor, `.cursorrules`; for Copilot,
`.github/copilot-instructions.md`; otherwise paste `skill/reference/traps.md`
into the conversation before starting.

**What it contains**

| file | |
|---|---|
| `SKILL.md` | the signing rules, the decisions to settle first, a checklist |
| `reference/traps.md` | every trap, with what it costs — read before writing signing code |
| `reference/rc-codes.md` | one authoritative RC table and what to do per class |

---

## Testing

```bash
composer install
vendor/bin/phpunit
```

If you change `SignatureBuilder`, the Appendix 1 examples must still pass. They
do not settle everything: the one signature by Borica in the tests covers a
string without the final dash. The dash comes from Table 10 and from production,
so **try a new terminal with a real reply before going live.**

---

## Upgrading from the P-OM-41 v5.0 edition

- `registration()` and `initialTokenized()` require `MerchantInfo`.
- `status()` requires the transaction type.
- On a callback, `isFinalFailure()` is true for issuer codes only. **If you cancel on it, add
  the status check above**, or orders refused with `-19`, `-20` or `-25` will
  stay pending.
- `ACTION=1` with `RC=00` is no longer `isSuccess()`; it is `isDuplicate()` and
  needs a status check. `ResponseCode::ACTION_SUCCESS` is gone.
- A reply to another terminal is not `isVerified()`. `BORICA_TERMINAL` must be
  the terminal the payment was made on.
- `MERCH_NAME` is mandatory: set `BORICA_MERCHANT_NAME` if `APP_NAME` is empty.
- No request is built while Borica's public key, or the next one if it is set,
  cannot be read.
- Amounts that are not plain numbers or are zero, an ORDER that is not six digits, and empty
  mandatory fields throw before anything is sent.
- An operation that gets no verified answer throws `OutcomeUnknownException` (a
  `BoricaException`) instead of returning a `Response`. After a broken
  connection it is no longer Laravel's `ConnectionException`; that one is its `getPrevious()`.
- `$response->loggable()` keeps the same allow-list of fields as `borica_logs`.
- `ResponseCode::customerMessage()` has a new text for `-21` and `-32`. Update
  your translations.
- `complete()`, `reverse()` and `refund()` send the four mandatory fields they
  used to omit, and take an optional `description` as their last argument.

---

## Going live

The dev gateway is open and useful. Production needs a different host, a
different terminal id, and different keys. You upload the certificate request
(`.csr`, never the private key) in the Merchant Portal and get the certificate
back there, separately from the terminal credentials, and neither works without the other.
On both integrations behind this package, waiting for those was longer than
writing the code.

---

## Licence

MIT. Not affiliated with or endorsed by Borica AD. Field definitions belong to
their specification; what is here is the experience of implementing against it.
