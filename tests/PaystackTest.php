<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Tests;

use VinWorld\VinPay\Data\Bank;
use VinWorld\VinPay\Data\Checkout;
use VinWorld\VinPay\Data\CheckoutInput;
use VinWorld\VinPay\Data\Customer;
use VinWorld\VinPay\Data\EventType;
use VinWorld\VinPay\Data\Payer;
use VinWorld\VinPay\Data\ResolvedAccount;
use VinWorld\VinPay\Data\TransactionStatus;
use VinWorld\VinPay\Environment;
use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\Http\HttpRequest;
use VinWorld\VinPay\Http\HttpResponse;
use VinWorld\VinPay\Money;
use VinWorld\VinPay\Providers\Paystack\PaystackProvider;
use VinWorld\VinPay\ProviderName;
use VinWorld\VinPay\Tests\Support\RoutedTransport;
use VinWorld\VinPay\VinPay;

final class PaystackTest extends TestCase
{
    private const KEY = 'sk_test_contractkey'; // gitleaks:allow (made-up key, never sent anywhere)
    private const RESTRICTED = 'rk_test_restrictedkey'; // gitleaks:allow (made-up key)
    private const SECRET = 'whsec_signingsecretone'; // gitleaks:allow (made-up secret)
    private const NEXT_SECRET = 'whsec_signingsecrettwo'; // gitleaks:allow (made-up secret)
    private const NOW = 1_760_270_400;
    private const VERIFY = 'GET /transaction/verify/ord_001';

    /** @param array<string, mixed> $routes */
    private static function pay(array $routes = [], ?RoutedTransport &$transport = null): VinPay
    {
        $transport = new RoutedTransport($routes);

        return VinPay::create(['provider' => 'paystack', 'api_key' => self::KEY], $transport);
    }

    private static function input(string $reference = 'ord_001'): CheckoutInput
    {
        return new CheckoutInput(
            reference: $reference,
            amount: Money::kobo(1_250_000),
            customer: new Customer('buyer@example.com', 'Ada Obi'),
            callbackUrl: 'https://app.example.com/pay/return',
            description: 'Order 001',
            metadata: ['orderId' => 'ord_001'],
        );
    }

    /** @param array<string, mixed> $changes */
    private static function verifyBody(array $changes = []): HttpResponse
    {
        $body = json_decode(self::fixture('paystack/verify-success.json'), true);
        $body['data'] = [...$body['data'], ...$changes];

        return self::json($body);
    }

    public function testCreateReadsTheEnvironmentAndFailsAtStartUp(): void
    {
        $create = static fn (array $config) => VinPay::create(['provider' => 'paystack', ...$config]);
        self::assertSame(Environment::Live, $create(['api_key' => 'rk_live_x'])->environment());
        self::assertSame(Environment::Test, $create(['api_key' => 'sk_test_x', 'expect_environment' => 'test'])->environment());
        self::fails(ErrorCode::AuthFailed, static fn () => $create(['api_key' => '']));
        self::fails(ErrorCode::AuthFailed, static fn () => $create([]));
        self::fails(ErrorCode::InvalidInput, static fn () => $create(['api_key' => 'pk_test_public']));
        self::fails(ErrorCode::InvalidInput, static fn () => $create(['api_key' => 'sk_test_x', 'expect_environment' => 'live']));
    }

    public function testKeysStayOutOfDumpsAndStackTraces(): void
    {
        $pay = VinPay::create(['provider' => 'paystack', 'api_key' => self::KEY, 'webhook_secret' => self::SECRET]);
        ob_start();
        var_dump($pay);
        $dump = (string) ob_get_clean();
        $error = self::fails(ErrorCode::InvalidInput, static fn () => VinPay::create(
            ['provider' => 'paystack', 'api_key' => self::KEY, 'expect_environment' => 'live'],
        ));
        foreach ([$dump . print_r($pay, true), print_r($error, true)] as $text) {
            self::assertStringNotContainsString(self::KEY, $text);
            self::assertStringNotContainsString(self::SECRET, $text);
        }
    }

    public function testCheckoutSendsKoboAsAStringWithTheBearerKey(): void
    {
        $pay = self::pay(['POST /transaction/initialize' => self::json([
            'status' => true,
            'data' => ['authorization_url' => 'https://checkout.paystack.com/abc123', 'access_code' => 'abc123', 'reference' => 'ord_001'],
        ])], $transport);
        self::assertEquals(
            new Checkout('https://checkout.paystack.com/abc123', 'ord_001', 'abc123'),
            $pay->checkout->create(self::input()),
        );
        $call = $transport->calls[0];
        self::assertSame('https://api.paystack.co/transaction/initialize', $call->url);
        self::assertSame('Bearer ' . self::KEY, $call->headers['Authorization']);
        self::assertSame([
            'email' => 'buyer@example.com',
            'amount' => '1250000',
            'currency' => 'NGN',
            'reference' => 'ord_001',
            'callback_url' => 'https://app.example.com/pay/return',
            'metadata' => ['orderId' => 'ord_001', 'customer_name' => 'Ada Obi', 'description' => 'Order 001'],
        ], json_decode((string) $call->body, true));

        $pay->checkout->create(new CheckoutInput('ord_001', Money::kobo(1), new Customer('a@b.co'), 'https://a.test'));
        self::assertStringEndsWith('"metadata":{}}', (string) $transport->calls[1]->body);
    }

    public function testAReusedReferenceBecomesDuplicateReference(): void
    {
        $pay = self::pay(['POST /transaction/initialize' => new HttpResponse(400, '{"status":false,"message":"Duplicate Transaction Reference"}')]);
        self::fails(ErrorCode::DuplicateReference, static fn () => $pay->checkout->create(self::input()));
    }

    public function testVerifyMapsASuccessfulTransaction(): void
    {
        $tx = self::pay([self::VERIFY => self::verifyBody()])->transactions->verify('ord_001', Money::kobo(1_250_000));
        self::assertSame(TransactionStatus::Succeeded, $tx->status);
        self::assertSame(ProviderName::Paystack, $tx->provider);
        self::assertSame('4099260516', $tx->providerReference);
        self::assertSame(1_250_000, $tx->amount->minor);
        self::assertSame(28_750, $tx->fees?->minor);
        self::assertSame('card', $tx->channel);
        self::assertSame('2026-12-18T09:15:42.000Z', self::utc($tx->paidAt));
        self::assertEquals(new Payer('buyer@example.com', 'Ada Obi'), $tx->customer);
        self::assertSame(['orderId' => 'ord_001', 'customer_name' => 'Ada Obi'], $tx->metadata);
        self::assertNull($tx->failureReason);
        self::assertSame('4081', $tx->raw['data']['authorization']['last4']);
        self::assertSame('[redacted]', $tx->raw['data']['authorization']['authorization_code']);
        self::assertStringNotContainsString('AUTH_secretreusablecode', print_r($tx, true));
    }

    public function testAShortPaymentIsFailedWithAmountMismatch(): void
    {
        $tx = self::pay([self::VERIFY => self::verifyBody()])->transactions->verify('ord_001', Money::kobo(2_000_000));
        self::assertSame(TransactionStatus::Failed, $tx->status);
        self::assertStringStartsWith('amount_mismatch', (string) $tx->failureReason);
    }

    public function testStatusesMapAndUnknownOnesStayPending(): void
    {
        $cases = ['success' => 'succeeded', 'failed' => 'failed', 'abandoned' => 'abandoned', 'reversed' => 'reversed',
            'ongoing' => 'pending', 'queued' => 'pending', 'something_new' => 'pending'];
        foreach ($cases as $status => $expected) {
            $body = self::verifyBody(['status' => $status, 'gateway_response' => 'Declined']);
            $tx = self::pay([self::VERIFY => $body])->transactions->verify('ord_001');
            self::assertSame($expected, $tx->status->value, $status);
            self::assertSame($expected !== 'succeeded', $tx->paidAt === null, $status);
            self::assertSame($expected === 'failed' ? 'Declined' : null, $tx->failureReason, $status);
        }
    }

    public function testMetadataSentBackAsAJsonStringOrEmptyIsHandled(): void
    {
        $cases = [['{"orderId":"ord_001","nested":{"a":1}}', ['orderId' => 'ord_001']], ['', []], [null, []], ['5', []], [['a', 'b'], []]];
        foreach ($cases as [$metadata, $expected]) {
            $tx = self::pay([self::VERIFY => self::verifyBody(['metadata' => $metadata])])->transactions->verify('ord_001');
            self::assertSame($expected, $tx->metadata);
        }
    }

    public function testUnknownReferencesAndWrongResponsesAreRefused(): void
    {
        $missing = new HttpResponse(400, '{"status":false,"message":"Transaction reference not found"}');
        self::fails(ErrorCode::NotFound, static fn () => self::pay([self::VERIFY => $missing])->transactions->verify('ord_001'));
        $odd = new HttpResponse(200, '{"status":false,"message":"Something odd"}');
        self::fails(ErrorCode::ProviderError, static fn () => self::pay([self::VERIFY => $odd])->transactions->verify('ord_001'), '/Something odd/');
        foreach ([['reference' => 'ord_other'], ['currency' => 'USD'], ['amount' => null], ['amount' => 1.5]] as $changes) {
            $body = self::verifyBody($changes);
            self::fails(ErrorCode::ProviderError, static fn () => self::pay([self::VERIFY => $body])->transactions->verify('ord_001'));
        }
    }

    public function testLegacyWebhooksVerifyTheRawBodyWithTheSecretKey(): void
    {
        $pay = self::pay();
        $body = self::fixture('paystack/webhook-charge-success.json');
        $good = hash_hmac('sha512', $body, self::KEY);
        $event = $pay->webhooks->parse($body, ['X-Paystack-Signature' => $good]);
        self::assertSame(EventType::PaymentSucceeded, $event->type);
        self::assertSame('charge.success:4099260516', $event->id);
        self::assertSame('ord_001', $event->reference);
        self::assertSame('2026-12-18T09:15:42.000Z', self::utc($event->occurredAt));
        self::assertStringNotContainsString('AUTH_secretreusablecode', print_r($event, true));

        $refused = [
            [$body, ['x-paystack-signature' => hash_hmac('sha512', $body, 'sk_test_other')]],
            [$body, []],
            [str_replace('1250000', '1', $body), ['x-paystack-signature' => $good]],
        ];
        foreach ($refused as [$candidate, $headers]) {
            self::fails(ErrorCode::InvalidSignature, static fn () => $pay->webhooks->parse($candidate, $headers));
        }
    }

    public function testWebhookEventNamesMapToVinPayEvents(): void
    {
        $cases = ['charge.failed' => 'payment.failed', 'transfer.success' => 'payout.succeeded', 'transfer.failed' => 'payout.failed',
            'transfer.reversed' => 'payout.failed', 'refund.processed' => 'refund.processed', 'subscription.create' => 'unknown'];
        foreach ($cases as $name => $expected) {
            $body = json_encode(['event' => $name, 'data' => ['id' => 7, 'reference' => 'trf_1']], JSON_THROW_ON_ERROR);
            $event = self::pay()->webhooks->parse($body, ['x-paystack-signature' => hash_hmac('sha512', $body, self::KEY)]);
            self::assertSame($expected, $event->type->value);
            self::assertSame("{$name}:7", $event->id);
        }
        foreach (['not json', '[]', '{}', '7'] as $body) {
            self::fails(ErrorCode::ProviderError, static fn () => self::pay()->webhooks->parse(
                $body,
                ['x-paystack-signature' => hash_hmac('sha512', $body, self::KEY)],
            ), label: $body);
        }
    }

    public function testBanksAreReadAcrossCursorPagesWithoutInactiveBanks(): void
    {
        $pay = self::pay(['GET /bank' => static fn (HttpRequest $request) => isset(RoutedTransport::query($request)['next'])
            ? new HttpResponse(200, '{"status":true,"data":[{"name":"Zenith Bank","code":"057","active":true,"is_deleted":false}],"meta":{"next":null}}')
            : new HttpResponse(200, '{"status":true,"data":[{"name":"Access Bank","code":"044","active":true},{"name":"Old Bank","code":"999","active":false}],"meta":{"next":"cursor2"}}'),
        ], $transport);
        self::assertEquals([new Bank('044', 'Access Bank'), new Bank('057', 'Zenith Bank')], $pay->banks->list());
        self::assertCount(2, $transport->calls);
        self::assertSame('nigeria', RoutedTransport::query($transport->calls[0])['country']);
        self::assertSame('cursor2', RoutedTransport::query($transport->calls[1])['next']);

        $endless = self::pay(['GET /bank' => new HttpResponse(200, '{"status":true,"data":[],"meta":{"next":"again"}}')]);
        self::fails(ErrorCode::ProviderError, static fn () => $endless->banks->list(), '/20 pages/');
    }

    public function testAccountResolve(): void
    {
        $pay = self::pay(['GET /bank/resolve' => new HttpResponse(200, '{"status":true,"data":{"account_number":"0123456789","account_name":"ADA OBI"}}')], $transport);
        self::assertEquals(new ResolvedAccount('0123456789', 'ADA OBI', '058'), $pay->banks->resolveAccount('0123456789', '058'));
        self::assertSame(['account_number' => '0123456789', 'bank_code' => '058'], RoutedTransport::query($transport->calls[0]));

        $missing = self::pay(['GET /bank/resolve' => new HttpResponse(422, '{"status":false,"message":"Could not resolve account name. Check parameters or try again."}')]);
        self::fails(ErrorCode::NotFound, static fn () => $missing->banks->resolveAccount('0123456789', '058'));
    }

    // Restricted keys and the Paystack-Signature scheme (signing secret, whsec_).

    /** @param string|list<string>|null $secret */
    private static function signedPay(string|array|null $secret): VinPay
    {
        return VinPay::fromProvider(new PaystackProvider(
            self::RESTRICTED,
            $secret,
            transport: new RoutedTransport(),
            now: static fn (): int => self::NOW,
        ));
    }

    /** @param list<string> $secrets */
    private static function signHeader(string $body, array $secrets, int $t = self::NOW): string
    {
        $parts = array_map(static fn (string $s): string => 'v1=whk_1:' . hash_hmac('sha512', "{$t}.{$body}", $s), $secrets);

        return implode(',', ["t={$t}", ...$parts]);
    }

    public function testARestrictedKeyWithoutASigningSecretExplainsWhatToConfigure(): void
    {
        self::fails(ErrorCode::InvalidInput, static fn () => self::signedPay(null)->webhooks->parse('{}', []), '/whsec_/');
        foreach (['not-a-secret', '', 'whsec_', [], [self::SECRET, 'sk_test_x']] as $bad) {
            self::fails(ErrorCode::InvalidInput, static fn () => self::signedPay($bad));
        }
    }

    public function testSignedWebhooksAreAcceptedIncludingDuringARotation(): void
    {
        $body = self::fixture('paystack/webhook-charge-success.json');
        $event = self::signedPay(self::SECRET)->webhooks->parse($body, ['Paystack-Signature' => [self::signHeader($body, [self::SECRET])]]);
        self::assertSame('charge.success:4099260516', $event->id);

        $header = ['paystack-signature' => self::signHeader($body, [self::SECRET, self::NEXT_SECRET])];
        self::assertSame($event->id, self::signedPay(self::NEXT_SECRET)->webhooks->parse($body, $header)->id);
        self::assertSame($event->id, self::signedPay([self::SECRET, self::NEXT_SECRET])->webhooks->parse($body, $header)->id);
        self::assertSame($event->id, self::signedPay([self::SECRET, self::NEXT_SECRET])->webhooks->parse(
            $body,
            ['paystack-signature' => self::signHeader($body, [self::NEXT_SECRET])],
        )->id);
    }

    public function testTheReplayWindowIs300SecondsEitherSide(): void
    {
        $body = self::fixture('paystack/webhook-charge-success.json');
        $parse = static fn (int $t) => self::signedPay(self::SECRET)->webhooks->parse(
            $body,
            ['paystack-signature' => self::signHeader($body, [self::SECRET], $t)],
        );
        self::assertSame('ord_001', $parse(self::NOW - 300)->reference);
        self::assertSame('ord_001', $parse(self::NOW + 300)->reference);
        self::fails(ErrorCode::InvalidSignature, static fn () => $parse(self::NOW - 301));
        self::fails(ErrorCode::InvalidSignature, static fn () => $parse(self::NOW + 301));
    }

    public function testBadSignedWebhooksAreRefused(): void
    {
        $body = self::fixture('paystack/webhook-charge-success.json');
        $good = self::signHeader($body, [self::SECRET]);
        $now = self::NOW;
        $refused = [
            [$body, ['paystack-signature' => self::signHeader($body, [self::NEXT_SECRET])]],
            [str_replace('1250000', '1', $body), ['paystack-signature' => $good]],
            [$body, ['paystack-signature' => str_replace("t={$now}", 't=' . ($now + 1), $good)]],
            [$body, ['paystack-signature' => "{$good},t={$now}"]],
            [$body, ['paystack-signature' => "t={$now}"]],
            [$body, ['paystack-signature' => strtoupper($good)]],
            [$body, ['paystack-signature' => '']],
            [$body, []],
            [$body, ['x-paystack-signature' => hash_hmac('sha512', $body, self::RESTRICTED)]],
        ];
        foreach ($refused as $i => [$candidate, $headers]) {
            self::fails(
                ErrorCode::InvalidSignature,
                static fn () => self::signedPay(self::SECRET)->webhooks->parse($candidate, $headers),
                label: "case {$i}",
            );
        }
    }

    public function testAnEventWithoutADataIdStillGetsAStableId(): void
    {
        $body = '{"event":"ping","data":{}}';
        $parse = static fn () => self::signedPay(self::SECRET)->webhooks->parse($body, ['paystack-signature' => self::signHeader($body, [self::SECRET])]);
        self::assertSame(EventType::Unknown, $parse()->type);
        self::assertMatchesRegularExpression('/^ping:[0-9a-f]{24}$/', $parse()->id);
        self::assertSame($parse()->id, $parse()->id);
    }
}
