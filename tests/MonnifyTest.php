<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Tests;

use Psr\SimpleCache\CacheInterface;
use VinWorld\VinPay\Data\Bank;
use VinWorld\VinPay\Data\Checkout;
use VinWorld\VinPay\Data\CheckoutInput;
use VinWorld\VinPay\Data\Customer;
use VinWorld\VinPay\Data\Payer;
use VinWorld\VinPay\Data\ResolvedAccount;
use VinWorld\VinPay\Data\TransactionStatus;
use VinWorld\VinPay\Data\WebhookEvent;
use VinWorld\VinPay\Environment;
use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\Http\HttpRequest;
use VinWorld\VinPay\Http\HttpResponse;
use VinWorld\VinPay\Money;
use VinWorld\VinPay\ProviderName;
use VinWorld\VinPay\Providers\Monnify\Mapping;
use VinWorld\VinPay\Tests\Support\ArrayCache;
use VinWorld\VinPay\Tests\Support\RoutedTransport;
use VinWorld\VinPay\VinPay;

final class MonnifyTest extends TestCase
{
    private const API_KEY = 'MK_TEST_CONTRACTKEY'; // gitleaks:allow (made-up key, never sent anywhere)
    private const SECRET = 'MADEUPSECRETFORCONTRACTTESTS'; // gitleaks:allow (made-up secret)
    private const LOGIN = 'POST /api/v1/auth/login';
    private const INIT = 'POST /api/v1/merchant/transactions/init-transaction';
    private const QUERY = 'GET /api/v2/merchant/transactions/query';
    private const BANKS = 'GET /api/v1/banks';

    /**
     * @param array<string, mixed> $routes
     * @param array<string, mixed> $config
     */
    private static function pay(
        array $routes = [],
        ?RoutedTransport &$transport = null,
        array $config = [],
        ?CacheInterface $cache = null,
    ): VinPay {
        $transport = new RoutedTransport([self::LOGIN => self::ok(['accessToken' => 'token-1', 'expiresIn' => 3600]), ...$routes]);

        return VinPay::create([
            'provider' => 'monnify',
            'api_key' => self::API_KEY,
            'secret_key' => self::SECRET,
            'contract_code' => '1234567890',
            ...$config,
        ], $transport, $cache);
    }

    private static function ok(mixed $body): HttpResponse
    {
        return self::json(['requestSuccessful' => true, 'responseMessage' => 'success', 'responseCode' => '0', 'responseBody' => $body]);
    }

    private static function failed(int $status, string $message): HttpResponse
    {
        return self::json(['requestSuccessful' => false, 'responseMessage' => $message], $status);
    }

    private static function input(string $reference = 'ord_001'): CheckoutInput
    {
        return new CheckoutInput(
            reference: $reference,
            amount: Money::kobo(1_250_050),
            customer: new Customer('buyer@example.com', 'Ada Obi'),
            callbackUrl: 'https://app.example.com/pay/return',
            description: 'Order 001',
            metadata: ['orderId' => 'ord_001'],
        );
    }

    private static function sign(string $body): string
    {
        return hash_hmac('sha512', $body, self::SECRET);
    }

    /** @param array<string, mixed> $payload */
    private static function parse(array $payload): WebhookEvent
    {
        $body = json_encode($payload, JSON_THROW_ON_ERROR);

        return self::pay()->webhooks->parse($body, ['monnify-signature' => self::sign($body)]);
    }

    public function testTheKeyPicksTheEnvironmentAndTheHost(): void
    {
        $test = self::pay([self::BANKS => self::ok([])], $transport);
        self::assertSame(Environment::Test, $test->environment());
        $test->banks->list();
        self::assertSame('https://sandbox.monnify.com/api/v1/auth/login', $transport->calls[0]->url);

        $live = self::pay([self::BANKS => self::ok([])], $transport, ['api_key' => 'MK_PROD_CONTRACTKEY']); // gitleaks:allow
        self::assertSame(Environment::Live, $live->environment());
        $live->banks->list();
        self::assertSame('https://api.monnify.com/api/v1/banks', $transport->calls[1]->url);
    }

    public function testCreateFailsAtStartUpOnMissingOrUnsafeSettings(): void
    {
        $cases = [
            [['api_key' => ''], ErrorCode::AuthFailed],
            [['api_key' => 'sk_test_x'], ErrorCode::InvalidInput],
            [['secret_key' => ' '], ErrorCode::AuthFailed],
            [['contract_code' => null], ErrorCode::InvalidInput],
            [['expect_environment' => 'live'], ErrorCode::InvalidInput],
            [['api_key' => 'MK_PROD_X', 'allow_unsigned_test_webhooks' => true], ErrorCode::InvalidInput], // gitleaks:allow
            [['allow_unsigned_test_webhooks' => 'true'], ErrorCode::InvalidInput],
        ];
        foreach ($cases as [$config, $code]) {
            self::fails($code, static fn () => self::pay(config: $config), label: (string) json_encode($config));
        }
    }

    public function testCheckoutLogsInThenSendsNairaAsANumber(): void
    {
        $url = 'https://sandbox.sdk.monnify.com/checkout/MNFY|20251201|000090';
        $pay = self::pay([self::INIT => self::ok([
            'transactionReference' => 'MNFY|20251201|000090', 'paymentReference' => 'ord_001', 'checkoutUrl' => $url,
        ])], $transport);
        self::assertEquals(new Checkout($url, 'ord_001', 'MNFY|20251201|000090'), $pay->checkout->create(self::input()));
        [$login, $init] = $transport->calls;
        self::assertSame('Basic ' . base64_encode(self::API_KEY . ':' . self::SECRET), $login->headers['Authorization']);
        self::assertNull($login->body);
        self::assertSame('Bearer token-1', $init->headers['Authorization']);
        self::assertSame(
            '{"amount":12500.5,"customerName":"Ada Obi","customerEmail":"buyer@example.com","paymentReference":"ord_001",'
            . '"paymentDescription":"Order 001","currencyCode":"NGN","contractCode":"1234567890",'
            . '"redirectUrl":"https://app.example.com/pay/return","metaData":{"orderId":"ord_001"}}',
            $init->body,
        );
    }

    public function testTheTokenIsReusedInMemoryAndAcrossRequestsThroughTheCache(): void
    {
        $routes = [self::BANKS => self::ok([])];
        $cache = new ArrayCache();
        $first = self::pay($routes, $transport, cache: $cache);
        $first->banks->list();
        $first->banks->list();
        self::assertCount(1, $transport->callsTo('/api/v1/auth/login'));
        self::assertSame([3540], array_values($cache->ttls));

        // A second PHP request: new objects, same cache.
        self::pay($routes, $transport, cache: $cache)->banks->list();
        self::assertCount(0, $transport->callsTo('/api/v1/auth/login'));
        self::assertSame('Bearer token-1', $transport->calls[0]->headers['Authorization']);

        // Other keys never see this token, and the cache key is a valid PSR-16 key without the API key in it.
        self::pay($routes, $transport, ['api_key' => 'MK_TEST_OTHER'], $cache)->banks->list(); // gitleaks:allow
        self::assertCount(1, $transport->callsTo('/api/v1/auth/login'));
        foreach (array_keys($cache->items) as $key) {
            self::assertMatchesRegularExpression('/^vinpay_monnify_[0-9a-f]{40}$/', $key);
        }
    }

    public function testExpiredShortLivedAndMalformedCachedTokensAreNotUsed(): void
    {
        $routes = [self::BANKS => self::ok([])];
        $cache = new ArrayCache();
        self::pay($routes, cache: $cache)->banks->list();
        $key = array_key_first($cache->items);
        foreach ([['token' => 'old', 'expires_at' => time() - 1], ['token' => 5], 'junk'] as $entry) {
            $cache->items[$key] = $entry;
            self::pay($routes, $transport, cache: $cache)->banks->list();
            self::assertCount(1, $transport->callsTo('/api/v1/auth/login'));
        }
        $short = self::pay([...$routes, self::LOGIN => self::ok(['accessToken' => 't', 'expiresIn' => 60])], $transport);
        $short->banks->list();
        $short->banks->list();
        self::assertCount(2, $transport->callsTo('/api/v1/auth/login'));
    }

    public function testACacheThatIsDownDoesNotStopPayments(): void
    {
        $pay = self::pay([self::BANKS => self::ok([])], $transport, cache: new ArrayCache(broken: true));
        $pay->banks->list();
        $pay->banks->list();
        self::assertCount(1, $transport->callsTo('/api/v1/auth/login'));
    }

    public function testARejectedStoredTokenTriggersOneNewLoginAndOneRetry(): void
    {
        $logins = 0;
        $cache = new ArrayCache();
        $routes = [
            self::LOGIN => static function () use (&$logins): HttpResponse {
                return self::ok(['accessToken' => 'token-' . ++$logins, 'expiresIn' => 3600]);
            },
            self::INIT => static fn (HttpRequest $request) => $request->headers['Authorization'] === 'Bearer token-1'
                ? self::failed(401, 'Token expired')
                : self::ok(['transactionReference' => 'MNFY|1', 'paymentReference' => 'ord_001', 'checkoutUrl' => 'https://x.test']),
        ];
        // A token that is fresh from login is not retried...
        $pay = self::pay($routes, $transport, cache: $cache);
        self::fails(ErrorCode::AuthFailed, static fn () => $pay->checkout->create(self::input()));
        self::assertSame(1, $logins);
        self::assertCount(1, $transport->callsTo('/api/v1/merchant/transactions/init-transaction'));

        // ...but the stored copy is: refused once, renewed, repeated once.
        $next = self::pay($routes, $transport, cache: $cache);
        self::assertSame('ord_001', $next->checkout->create(self::input())->reference);
        self::assertSame(2, $logins);
        self::assertCount(2, $transport->callsTo('/api/v1/merchant/transactions/init-transaction'));

        // A key that no longer works stops after one repeat.
        $refusing = self::pay([self::BANKS => self::failed(401, 'Revoked')], $transport, cache: $cache);
        self::fails(ErrorCode::AuthFailed, static fn () => $refusing->banks->list());
        self::assertCount(2, $transport->callsTo('/api/v1/banks'));
    }

    public function testCheckoutErrors(): void
    {
        $busy = self::pay([self::INIT => self::failed(503, 'busy')], $transport);
        self::fails(ErrorCode::ProviderUnavailable, static fn () => $busy->checkout->create(self::input()));
        self::assertCount(1, $transport->callsTo('/api/v1/merchant/transactions/init-transaction'), 'never retried');

        $cases = [
            [self::failed(422, 'Duplicate payment reference'), ErrorCode::DuplicateReference],
            [self::ok(['transactionReference' => 'MNFY|x', 'paymentReference' => 'someone_else', 'checkoutUrl' => 'https://x.test']), ErrorCode::ProviderError],
            [self::ok(['paymentReference' => 'ord_001']), ErrorCode::ProviderError],
        ];
        foreach ($cases as [$response, $code]) {
            $pay = self::pay([self::INIT => $response]);
            self::fails($code, static fn () => $pay->checkout->create(self::input()));
        }
        $wrongKeys = self::pay([self::LOGIN => self::failed(401, 'Invalid client credentials')], $transport);
        self::fails(ErrorCode::AuthFailed, static fn () => $wrongKeys->banks->list(), '/Invalid client credentials/');
        self::assertCount(1, $transport->calls);
    }

    public function testVerifyMapsAPaidTransactionExactly(): void
    {
        $pay = self::pay([self::QUERY => new HttpResponse(200, self::fixture('monnify/query-paid.json'))], $transport);
        $tx = $pay->transactions->verify('ord_001', Money::kobo(1_250_000));
        self::assertSame(['paymentReference' => 'ord_001'], RoutedTransport::query($transport->calls[1]));
        self::assertSame(TransactionStatus::Succeeded, $tx->status);
        self::assertSame(ProviderName::Monnify, $tx->provider);
        self::assertSame('MNFY|67|20251201111957|000283', $tx->providerReference);
        self::assertSame(1_250_000, $tx->amount->minor);
        self::assertSame(18_750, $tx->fees?->minor);
        self::assertSame('card', $tx->channel);
        // 2:20:20 PM in Lagos (UTC+1) is 13:20:20 UTC.
        self::assertSame('2025-12-01T13:20:20.000Z', self::utc($tx->paidAt));
        self::assertEquals(new Payer('buyer@example.com', 'Ada Obi'), $tx->customer);
        self::assertSame(['orderId' => 'ord_001'], $tx->metadata);
        self::assertNull($tx->failureReason);
        self::assertSame('[redacted]', $tx->raw['responseBody']['cardDetails']['cardToken']);

        $short = $pay->transactions->verify('ord_001', Money::kobo(2_000_000));
        self::assertSame(TransactionStatus::Failed, $short->status);
        self::assertStringStartsWith('amount_mismatch', (string) $short->failureReason);
    }

    public function testEveryStatusMapsSafely(): void
    {
        $cases = ['PAID' => 'succeeded', 'OVERPAID' => 'succeeded', 'PARTIALLY_PAID' => 'failed', 'FAILED' => 'failed',
            'REVERSED' => 'reversed', 'CANCELLED' => 'abandoned', 'EXPIRED' => 'abandoned', 'PENDING' => 'pending', 'NEW' => 'pending'];
        foreach ($cases as $status => $expected) {
            $tx = self::pay([self::QUERY => self::ok([
                'transactionReference' => 'MNFY|1', 'paymentReference' => 'ord_001', 'totalPayable' => '12500.00',
                'amountPaid' => $status === 'PENDING' ? '0.00' : 12500, 'paymentStatus' => $status, 'currency' => 'NGN', 'paidOn' => null,
            ])])->transactions->verify('ord_001');
            self::assertSame($expected, $tx->status->value, $status);
            self::assertSame(1_250_000, $tx->amount->minor, $status);
            self::assertSame($expected === 'failed' ? strtolower($status) : null, $tx->failureReason);
            self::assertNull($tx->paidAt);
        }
    }

    public function testUnpaidZeroAmountsAndUnknownReferences(): void
    {
        $unpaid = self::pay([self::QUERY => self::ok([
            'paymentReference' => 'ord_001', 'amountPaid' => '0.00', 'totalPayable' => '0.00', 'paymentStatus' => 'PENDING',
        ])])->transactions->verify('ord_001', Money::kobo(1_250_000));
        self::assertSame([TransactionStatus::Pending, 0], [$unpaid->status, $unpaid->amount->minor]);

        foreach ([404, 422] as $status) {
            $pay = self::pay([self::QUERY => self::failed($status, 'Could not find transaction with the specified payment reference')]);
            self::fails(ErrorCode::NotFound, static fn () => $pay->transactions->verify('ord_missing'));
        }
    }

    public function testVerifyAcceptsMonnifyGeneratedReferencesButCheckoutDoesNot(): void
    {
        $ref = 'MNFY|08|20261118142510|000035';
        $pay = self::pay([self::QUERY => self::ok([
            'transactionReference' => $ref, 'paymentReference' => $ref, 'amountPaid' => '5000.00', 'paymentStatus' => 'PAID',
            'currency' => 'NGN', 'paidOn' => '18/11/2026 2:25:10 PM',
        ])], $transport);
        $tx = $pay->transactions->verify($ref);
        self::assertSame([$ref, true], [$tx->reference, $tx->succeeded()]);
        self::assertSame(['paymentReference' => $ref], RoutedTransport::query($transport->calls[1]));
        self::fails(ErrorCode::InvalidInput, static fn () => $pay->checkout->create(self::input($ref)));
    }

    public function testSignedWebhooksAreAcceptedAndBadOnesRefused(): void
    {
        $body = self::fixture('monnify/webhook-successful-transaction.json');
        $event = self::pay()->webhooks->parse($body, ['Monnify-Signature' => strtoupper(self::sign($body))]);
        self::assertSame('payment.succeeded', $event->type->value);
        self::assertSame('SUCCESSFUL_TRANSACTION:MNFY|04|20251201112842|000170', $event->id);
        self::assertSame('ord_001', $event->reference);
        self::assertSame('2025-12-01T10:28:42.615Z', self::utc($event->occurredAt));

        $tampered = str_replace('"amountPaid":12500', '"amountPaid":1', $body);
        $refused = [[$tampered, ['monnify-signature' => self::sign($body)]], [$body, ['monnify-signature' => 'abc']], [$body, []]];
        foreach ($refused as [$candidate, $headers]) {
            self::fails(ErrorCode::InvalidSignature, static fn () => self::pay()->webhooks->parse($candidate, $headers));
        }
    }

    public function testUnsignedSandboxWebhooksNeedAnOptIn(): void
    {
        $body = self::fixture('monnify/webhook-successful-transaction.json');
        self::fails(ErrorCode::InvalidSignature, static fn () => self::pay()->webhooks->parse($body, []), '/allow_unsigned_test_webhooks/');
        $relaxed = self::pay(config: ['allow_unsigned_test_webhooks' => true]);
        self::assertSame('payment.succeeded', $relaxed->webhooks->parse($body, [])->type->value);
        foreach (['abc', ''] as $bad) {
            self::fails(ErrorCode::InvalidSignature, static fn () => $relaxed->webhooks->parse($body, ['monnify-signature' => $bad]));
        }
    }

    public function testPayoutRefundAndUnknownWebhooks(): void
    {
        $payout = self::parse(['eventType' => 'SUCCESSFUL_DISBURSEMENT', 'eventData' => [
            'transactionReference' => 'MFDS|20251201032332|002431', 'reference' => 'payout_001', 'completedOn' => '01/12/2025 3:23:38 AM',
        ]]);
        self::assertSame(['payout.succeeded', 'payout_001'], [$payout->type->value, $payout->reference]);
        self::assertSame('2025-12-01T02:23:38.000Z', self::utc($payout->occurredAt));

        $failed = self::parse(['eventType' => 'FAILED_DISBURSEMENT', 'eventData' => ['reference' => 'payout_002']]);
        self::assertSame(['payout.failed', 'FAILED_DISBURSEMENT:payout_002'], [$failed->type->value, $failed->id]);

        $refund = self::parse(['eventType' => 'SUCCESSFUL_REFUND', 'eventData' => ['refundReference' => 'ref_1', 'transactionReference' => 'MNFY|9']]);
        self::assertSame(['refund.processed', 'ref_1'], [$refund->type->value, $refund->reference]);

        $settlement = self::parse(['eventType' => 'SETTLEMENT', 'eventData' => []]);
        self::assertSame('unknown', $settlement->type->value);
        self::assertMatchesRegularExpression('/^SETTLEMENT:[0-9a-f]{24}$/', $settlement->id);
        self::fails(ErrorCode::ProviderError, static fn () => self::parse(['eventData' => []]));
    }

    public function testDatesAreReadAsLagosTimeWhateverTheServerTimezone(): void
    {
        $old = date_default_timezone_get();
        try {
            foreach (['UTC', 'America/New_York'] as $timezone) {
                date_default_timezone_set($timezone);
                $cases = ['25/07/2022 12:05:09 AM' => '2022-07-24T23:05:09.000Z', '25/07/2022 12:05:09 PM' => '2022-07-25T11:05:09.000Z',
                    '2021-11-17T11:28:42' => '2021-11-17T10:28:42.000Z', '2021-11-17T11:28:42.000+00:00' => '2021-11-17T11:28:42.000Z',
                    '31/02/2025 1:00:00 PM' => null, 'tomorrow' => null, '' => null];
                foreach ($cases as $text => $expected) {
                    self::assertSame($expected, self::utc(Mapping::date($text)), $text);
                }
            }
        } finally {
            date_default_timezone_set($old);
        }
    }

    public function testBanksAndAccounts(): void
    {
        $validate = 'GET /api/v2/disbursements/account/validate';
        $pay = self::pay([
            self::BANKS => self::ok([['name' => 'GTBank', 'code' => '058'], ['name' => 'Broken', 'code' => '']]),
            $validate => self::ok(['accountNumber' => '0123456789', 'accountName' => 'ADA OBI', 'bankCode' => '058']),
        ], $transport);
        self::assertEquals([new Bank('058', 'GTBank')], $pay->banks->list());
        self::assertEquals(new ResolvedAccount('0123456789', 'ADA OBI', '058'), $pay->banks->resolveAccount('0123456789', '058'));
        self::assertSame(['accountNumber' => '0123456789', 'bankCode' => '058'], RoutedTransport::query($transport->calls[2]));

        $missing = self::pay([$validate => self::failed(400, 'Invalid account number')]);
        self::fails(ErrorCode::NotFound, static fn () => $missing->banks->resolveAccount('0123456789', '058'));
    }
}
