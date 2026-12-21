<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Tests;

use ArrayIterator;
use VinWorld\VinPay\Data\CheckoutInput;
use VinWorld\VinPay\Data\Customer;
use VinWorld\VinPay\Data\EventType;
use VinWorld\VinPay\Data\ResolvedAccount;
use VinWorld\VinPay\Data\TransactionStatus;
use VinWorld\VinPay\Environment;
use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\Money;
use VinWorld\VinPay\ProviderName;
use VinWorld\VinPay\Testing\FakeProvider;
use VinWorld\VinPay\VinPay;

final class VinPayTest extends TestCase
{
    private FakeProvider $fake;
    private VinPay $pay;

    protected function setUp(): void
    {
        $this->fake = new FakeProvider(['058:0123456789' => 'ADA OBI']);
        $this->pay = VinPay::fromProvider($this->fake);
    }

    /** @param array<string, mixed> $overrides */
    private static function input(array $overrides = []): CheckoutInput
    {
        return new CheckoutInput(...[
            'reference' => 'ord_001',
            'amount' => Money::kobo(1_250_000),
            'customer' => new Customer('buyer@example.com', 'Ada Obi'),
            'callbackUrl' => 'https://app.example.com/pay/return',
            'metadata' => ['orderId' => 'ord_001'],
            ...$overrides,
        ]);
    }

    public function testAFullPayment(): void
    {
        self::assertSame(ProviderName::Fake, $this->pay->providerName());
        self::assertSame(Environment::Test, $this->pay->environment());
        self::assertSame($this->fake, $this->pay->provider());

        $checkout = $this->pay->checkout->create(self::input());
        self::assertStringStartsWith('https://', $checkout->paymentUrl);
        self::assertSame('ord_001', $checkout->reference);
        self::assertSame(TransactionStatus::Pending, $this->pay->transactions->verify('ord_001')->status);

        $this->fake->complete('ord_001');
        $tx = $this->pay->transactions->verify('ord_001', Money::kobo(1_250_000));
        self::assertTrue($tx->succeeded());
        self::assertSame(1_250_000, $tx->amount->minor);
        self::assertSame(['orderId' => 'ord_001'], $tx->metadata);

        $webhook = $this->fake->webhookFor('ord_001');
        $event = $this->pay->webhooks->parse($webhook->body, $webhook->headers);
        self::assertSame(EventType::PaymentSucceeded, $event->type);
        self::assertSame('ord_001', $event->reference);
        self::assertNotNull($event->occurredAt);

        // Laravel and Symfony pass an iterable of lists, with lower-case names.
        $bag = new ArrayIterator(array_map(static fn (string $value): array => [$value], $webhook->headers));
        self::assertSame($event->id, $this->pay->webhooks->parse($webhook->body, $bag)->id);
    }

    public function testAShortPaymentIsReportedAsFailedWithTheReason(): void
    {
        $this->pay->checkout->create(self::input());
        $this->fake->complete('ord_001', paidAmount: Money::kobo(100));
        $tx = $this->pay->transactions->verify('ord_001', Money::kobo(1_250_000));
        self::assertSame(TransactionStatus::Failed, $tx->status);
        self::assertSame('amount_mismatch: expected 12500.00 NGN, received 1.00 NGN', $tx->failureReason);
    }

    public function testVerifyKeepsTheProviderStatusWhenNotSucceeded(): void
    {
        $this->pay->checkout->create(self::input());
        $this->fake->complete('ord_001', TransactionStatus::Abandoned);
        self::assertSame(TransactionStatus::Abandoned, $this->pay->transactions->verify('ord_001', Money::kobo(1))->status);
    }

    public function testATamperedOrUnsignedWebhookIsRefused(): void
    {
        $this->pay->checkout->create(self::input());
        $webhook = $this->fake->webhookFor('ord_001');
        $tampered = str_replace('ord_001', 'ord_999', $webhook->body);
        self::fails(ErrorCode::InvalidSignature, fn () => $this->pay->webhooks->parse($tampered, $webhook->headers));
        self::fails(ErrorCode::InvalidSignature, fn () => $this->pay->webhooks->parse($webhook->body, []));
    }

    public function testParsedJsonInsteadOfTheRawBodyIsAClearInputError(): void
    {
        self::fails(ErrorCode::InvalidInput, fn () => $this->pay->webhooks->parse(['id' => 'x'], []), '/raw request body/');
    }

    public function testCheckoutInputIsValidatedBeforeTheProviderIsCalled(): void
    {
        $bad = [
            ['reference' => 'has space'], ['reference' => ''], ['reference' => "ord_001\n"], ['reference' => 'MNFY|1'],
            ['reference' => str_repeat('a', 101)], ['amount' => Money::kobo(0)],
            ['customer' => new Customer('not-an-email')], ['customer' => new Customer("a@b.co\n")],
            ['customer' => new Customer('a@b.co', str_repeat('x', 201))], ['customer' => new Customer('a@b.co', phone: str_repeat('1', 21))],
            ['callbackUrl' => 'http://app.example.com/return'], ['callbackUrl' => 'not a url'], ['callbackUrl' => '/return'],
            ['callbackUrl' => 'http://localhost.evil.test/'], ['callbackUrl' => 'http://localhost@evil.test/'],
            ['callbackUrl' => 'http://localhost\\@evil.test/'], ['callbackUrl' => 'javascript:alert(1)'],
            ['metadata' => ['nested' => ['a' => 1]]], ['metadata' => ['a' => null]], ['metadata' => ['a' => NAN]],
            ['metadata' => array_fill(0, 51, 'x')], ['description' => str_repeat('x', 501)],
        ];
        foreach ($bad as $overrides) {
            self::fails(
                ErrorCode::InvalidInput,
                fn () => $this->pay->checkout->create(self::input($overrides)),
                label: var_export($overrides, true),
            );
        }
        foreach (['http://localhost:3000/return', 'http://127.0.0.1/r', 'http://[::1]:8000/r'] as $i => $url) {
            $this->pay->checkout->create(self::input(['reference' => "ok_{$i}", 'callbackUrl' => $url]));
        }
        // Length limits count characters, not bytes.
        $this->pay->checkout->create(self::input(['reference' => 'ok_utf8', 'description' => str_repeat('₦', 500)]));
    }

    public function testReusedAndUnknownReferences(): void
    {
        $this->pay->checkout->create(self::input());
        self::fails(ErrorCode::DuplicateReference, fn () => $this->pay->checkout->create(self::input()));
        self::fails(ErrorCode::NotFound, fn () => $this->pay->transactions->verify('ord_missing'));
        self::fails(ErrorCode::NotFound, fn () => $this->pay->transactions->verify('MNFY|08|2026|000035'));
        self::fails(ErrorCode::InvalidInput, fn () => $this->pay->transactions->verify('../banks'));
    }

    public function testBanksAndAccounts(): void
    {
        self::assertNotEmpty($this->pay->banks->list());
        self::assertEquals(
            new ResolvedAccount('0123456789', 'ADA OBI', '058'),
            $this->pay->banks->resolveAccount('0123456789', '058'),
        );
        self::fails(ErrorCode::NotFound, fn () => $this->pay->banks->resolveAccount('0123456789', '044'));
        foreach ([['123', '058'], ['0123456789', 'GTB'], ["0123456789\n", '058']] as [$account, $bank]) {
            self::fails(ErrorCode::InvalidInput, fn () => $this->pay->banks->resolveAccount($account, $bank));
        }
    }

    public function testCreateRefusesUnknownProvidersAndSettings(): void
    {
        self::fails(ErrorCode::InvalidInput, static fn () => VinPay::create(['provider' => 'stripe']), '/supports: paystack, flutterwave, monnify/');
        self::fails(ErrorCode::InvalidInput, static fn () => VinPay::create([]), '/Unknown provider ""/');
        $base = ['provider' => 'paystack', 'api_key' => 'sk_test_x'];
        self::fails(ErrorCode::InvalidInput, static fn () => VinPay::create([...$base, 'webhookSecret' => 'x']), '/Unknown VinPay setting: webhookSecret/');
        self::fails(ErrorCode::InvalidInput, static fn () => VinPay::create([...$base, 'timeout_ms' => '5000']), '/timeout_ms/');
        self::fails(ErrorCode::InvalidInput, static fn () => VinPay::create([...$base, 'expect_environment' => 'production']), '/expect_environment/');
    }
}
