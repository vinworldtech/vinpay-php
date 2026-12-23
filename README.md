# VinPay for PHP

One API for **Paystack**, **Flutterwave** and **Monnify**. Write your payment code once and
switch providers by changing a key. Works in any PHP 8.2+ project, with optional Laravel support.

> **Status: 0.1.** All three providers are supported: checkout, verify, webhooks, the bank list and
> account resolve. 1.0 is the first release recommended for production.
> The Node.js version is [vinpay-node](https://github.com/vinworldtech/vinpay-node).

## Install

VinPay is not on Packagist yet, so tell Composer where the repository is. In your app's
`composer.json`:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/vinworldtech/vinpay-php" }
    ]
}
```

Then:

```bash
composer require vinworld/vinpay:dev-main
```

Once a version is tagged, use it instead: `composer require vinworld/vinpay:^0.1`.

Requires PHP 8.2 or later (64-bit) with `curl`, `json` and `mbstring`.

## Quick start

```php
use VinWorld\VinPay\Data\CheckoutInput;
use VinWorld\VinPay\Data\Customer;
use VinWorld\VinPay\Money;
use VinWorld\VinPay\VinPay;

$pay = VinPay::create([
    'provider' => 'paystack',
    'api_key' => $_ENV['PAYSTACK_API_KEY'],               // rk_test_... or rk_live_...
    'webhook_secret' => $_ENV['PAYSTACK_WEBHOOK_SECRET'], // whsec_..., needed for webhooks
]);

$checkout = $pay->checkout->create(new CheckoutInput(
    reference: $order->id,                    // your own unique id, reused on retry
    amount: Money::kobo($order->total_kobo),  // NGN 12,500.00 is Money::kobo(1_250_000)
    customer: new Customer(email: $user->email, name: $user->name),
    callbackUrl: 'https://yourapp.com/pay/return',
    metadata: ['orderId' => $order->id],
));
// Redirect the customer to $checkout->paymentUrl.

// After the redirect or a webhook, always verify server-side:
$tx = $pay->transactions->verify($order->id, Money::kobo($order->total_kobo));
if ($tx->succeeded()) {
    // Fulfil the order. A payment for a different amount comes back as failed,
    // with $tx->failureReason "amount_mismatch: ...".
}
```

`$tx->status` is `Pending`, `Succeeded`, `Failed`, `Abandoned` or `Reversed`. Times such as
`$tx->paidAt` are `DateTimeImmutable` in UTC.

### Settings per provider

| Provider | Settings |
| -------- | -------- |
| `paystack` | `api_key`, `webhook_secret` (a string, or a list of two during a rotation) |
| `flutterwave` | `secret_key`, `webhook_secret_hash` |
| `monnify` | `api_key`, `secret_key`, `contract_code`, `allow_unsigned_test_webhooks` |
| all | `expect_environment` (`test` or `live`), `timeout_ms` (default 12000), `base_url` |

A setting that is `null` counts as not set. An unknown setting is an error, so a typo cannot
quietly switch off a check. You can also build an adapter directly, with named arguments:
`VinPay::fromProvider(new PaystackProvider(apiKey: '...'))`.

## Laravel (11 and 12)

The service provider is discovered automatically. Set the keys in `.env`:

```dotenv
VINPAY_PROVIDER=paystack
VINPAY_EXPECT_ENVIRONMENT=live   # optional, see below

PAYSTACK_API_KEY=
PAYSTACK_WEBHOOK_SECRET=

FLUTTERWAVE_SECRET_KEY=
FLUTTERWAVE_WEBHOOK_HASH=

MONNIFY_API_KEY=
MONNIFY_SECRET_KEY=
MONNIFY_CONTRACT_CODE=
MONNIFY_ALLOW_UNSIGNED_TEST_WEBHOOKS=false
```

Then ask for the client anywhere Laravel resolves dependencies:

```php
use VinWorld\VinPay\VinPay;

public function store(Request $request, VinPay $pay)
{
    $checkout = $pay->checkout->create(/* ... */);

    return redirect()->away($checkout->paymentUrl);
}
```

If you use more than one provider, inject `VinWorld\VinPay\Laravel\VinPayManager` and call
`$manager->using('monnify')`. To change the config file, run:

```bash
php artisan vendor:publish --tag=vinpay-config
```

## Webhooks

Signatures are computed over the exact bytes received, so pass the raw body:

```php
// Laravel. Exclude this route from CSRF protection, or put it in routes/api.php.
Route::post('/webhooks/pay', function (Request $request, VinPay $pay) {
    try {
        $event = $pay->webhooks->parse($request->getContent(), $request->headers);
    } catch (VinPayException $error) {
        report($error);

        return response('', 401);
    }
    // 1. Store the event under a unique (provider, $event->id) key. A duplicate is already handled.
    // 2. Reply 200 now and process in a queued job.
    // 3. In the job, call $pay->transactions->verify($event->reference, ...) and act only on that.
    return response('', 200);
});
```

Without Laravel: `$pay->webhooks->parse(file_get_contents('php://input'), getallheaders())`.

`$event->type` is `PaymentSucceeded`, `PaymentFailed`, `PayoutSucceeded`, `PayoutFailed`,
`RefundProcessed` or `Unknown`. The original body is in `$event->raw`.

| Provider | Signature header | Check | Event id |
| -------- | ---------------- | ----- | -------- |
| Paystack | `Paystack-Signature` | HMAC-SHA512 of `t.<raw body>` with your `whsec_` secret; `t` must be within 300 s; every `v1` is checked | `<event>:<data.id>` |
| Paystack (older accounts) | `x-paystack-signature` | HMAC-SHA512 of the raw body with an `sk_` key. Used only when no `webhook_secret` is set | same |
| Monnify | `monnify-signature` | HMAC-SHA512 of the raw body with your secret key | `<eventType>:<transactionReference>` |
| Flutterwave | `verif-hash` | Equal to the `webhook_secret_hash` you set on the dashboard. Flutterwave has no HMAC, so step 3 matters most | `<event>:<data.id>` |

Paystack's restricted keys (`rk_`) cannot verify webhooks, so set `webhook_secret` (Developers >
API configuration > webhook signing secret).

**Monnify does not sign sandbox webhooks**, only live ones. With a test key, set
`allow_unsigned_test_webhooks` to accept them. It is refused with a live key, and a signature that
is present is always checked.

Reusable card tokens (Paystack's `authorization_code`, Monnify's `cardToken`, Flutterwave's card `token`) are replaced by
`[redacted]` in `raw`, because with your keys they can charge the card again.

## Test or live is decided by your key

| Provider | Test key starts with | Live key starts with |
| -------- | -------------------- | -------------------- |
| Paystack | `rk_test_` or `sk_test_` | `rk_live_` or `sk_live_` |
| Flutterwave | `FLWSECK_TEST-` | `FLWSECK-` |
| Monnify | `MK_TEST_` (API key) | `MK_PROD_` (API key) |

`$pay->environment()` tells you which one is in use. Set `expect_environment` to `live` in
production, and a test key deployed by mistake is refused instead of quietly taking sandbox payments.
A missing key is always an error (`auth_failed`). VinPay never falls back to a fake checkout page.

## Money is always integer kobo

`Money::kobo()` takes an `int` and refuses floats and strings. If your database returns amounts as
strings, cast them first: `Money::kobo((int) $row->amount_kobo)`. VinPay converts to each
provider's format with string arithmetic, so PHP's `precision` and `serialize_precision` settings
cannot change an amount. `Money::kobo(1_250_050)->toMajorString()` is `"12500.50"`.

## Errors

Every failure is a `VinPayException` with a stable `$errorCode`:

| `$errorCode->value` | Meaning | `$retryable` |
| ------------------- | ------- | ------------ |
| `invalid_input` | Validation failed before any network call | false |
| `auth_failed` | Missing, wrong or revoked key | false |
| `not_found` | Reference unknown to the provider | false |
| `duplicate_reference` | Reference already used | false |
| `invalid_signature` | Webhook signature does not match | false |
| `provider_unavailable` | Timeout, 5xx or network error | true |
| `rate_limited` | The provider throttled the request | true |
| `provider_error` | Any other refusal from the provider | false |

`getCode()` is always 0: PHP reserves it for integers, so use `$errorCode`. Reads are retried
automatically on retryable errors. Writes such as `checkout->create` are not: retry them yourself
with the **same reference**.

## Monnify's access token

Monnify needs a login before other calls. PHP requests do not share memory, so without a cache
every request that calls Monnify logs in once. In Laravel the token goes into your cache store
automatically (`VINPAY_CACHE_STORE` picks another one). Elsewhere, pass any PSR-16 cache:

```php
$pay = VinPay::create($config, cache: $psr16Cache);
```

The token gives access to your Monnify account for up to an hour, so use a private cache store. If
the cache is down, VinPay logs in again and carries on.

## Testing your app

`FakeProvider` runs in memory and never makes a network call:

```php
use VinWorld\VinPay\Testing\FakeProvider;

$fake = new FakeProvider(accounts: ['058:0123456789' => 'ADA OBI']);
$pay = VinPay::fromProvider($fake);
// In a Laravel test: $this->app->instance(VinPay::class, $pay);

$pay->checkout->create(/* reference ord_1 */);
$fake->complete('ord_1');                // or another TransactionStatus, or a short paidAmount
$webhook = $fake->webhookFor('ord_1');   // ->body and correctly signed ->headers
```

## Provider differences worth knowing

- **Monnify, unpaid transactions:** Monnify reports the amount as 0.00 until the customer pays, so
  a pending payment has `$tx->amount->minor === 0`. An expected amount is only judged on succeeded
  payments.
- **Monnify, fees:** `fees` is the amount paid minus the settlement amount.
- **Monnify, statuses:** `OVERPAID` counts as succeeded (and an expected amount flags the
  difference); `PARTIALLY_PAID` counts as failed.
- **Flutterwave, before payment:** the transaction exists only once the customer starts paying, so
  `verify` right after checkout throws `not_found`. Treat it as "not paid yet".
- **Flutterwave, reused references:** accepted when the payment link is created, so
  `duplicate_reference` cannot be detected at checkout. Keep references unique.
- **Flutterwave, amounts:** `amount` is what the order asked for; a fee passed on to the payer is in
  `charged_amount` inside `raw`. A fee with sub-kobo digits is reported as `fees: null`.

## Development

```bash
composer install
composer test      # offline, never calls a real provider
composer analyse   # PHPStan, level max
```

`composer sandbox` calls the providers' test modes. A live key is refused before any request, and a
provider without keys is skipped. It reads these from the environment:
`PAYSTACK_TEST_API_KEY` (restricted keys need **Transactions: Write**),
`FLUTTERWAVE_TEST_SECRET_KEY`, and `MONNIFY_TEST_API_KEY`, `MONNIFY_TEST_SECRET_KEY`,
`MONNIFY_TEST_CONTRACT_CODE`.

## License

MIT © VinTechWorld
