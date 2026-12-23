# Changelog

All notable changes to `vinworld/vinpay` are recorded here. Versions follow semantic versioning.

## 0.1.0 (unreleased)

First PHP release, with the behaviour of `@vinworld/vinpay` 0.3.0 for Node.js.

- `VinPay::create()` for Paystack, Flutterwave and Monnify: `checkout->create`,
  `transactions->verify`, `webhooks->parse`, `banks->list` and `banks->resolveAccount`.
- Test or live comes from the key, with an optional `expect_environment` guard. Missing keys and
  unknown settings fail at start-up.
- Money is integer kobo. Amounts are read and sent without float arithmetic, whatever the
  `precision` and `serialize_precision` settings.
- Webhook signatures are checked over the raw body in constant time, before parsing.
- Reads are retried on retryable errors. Writes are not, apart from Monnify's one repeat after a
  refused stored token.
- Monnify's access token is kept in memory and can be shared through any PSR-16 cache.
- Laravel 11 and 12: auto-discovered service provider, publishable config, `VinPay` in the
  container and `VinPayManager` for apps with several providers.
- `FakeProvider` for tests.
- Keys and card tokens stay out of dumps, stack traces and `raw`, Flutterwave's card `token` included.
- `base_url` must use https, except for localhost, so a key is never sent unencrypted.
- Checked against all three sandboxes: checkout of NGN 100.50, verify before payment, unknown and
  reused references, and the bank list. Paystack was checked with a restricted key, and
  Flutterwave's account resolve with its documented test account.
