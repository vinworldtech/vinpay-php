<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Tests;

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
use VinWorld\VinPay\Http\HttpResponse;
use VinWorld\VinPay\Money;
use VinWorld\VinPay\ProviderName;
use VinWorld\VinPay\Tests\Support\RoutedTransport;
use VinWorld\VinPay\VinPay;

final class FlutterwaveTest extends TestCase
{
    private const KEY = 'FLWSECK_TEST-contractkey-X'; // gitleaks:allow (made-up key, never sent anywhere)
    private const HASH = 'made-up-secret-hash';
    private const VERIFY = 'GET /v3/transactions/verify_by_reference';

    /**
     * @param array<string, mixed> $routes
     * @param array<string, mixed> $config
     */
    private static function pay(array $routes = [], ?RoutedTransport &$transport = null, array $config = []): VinPay
    {
        $transport = new RoutedTransport($routes);

        return VinPay::create(
            ['provider' => 'flutterwave', 'secret_key' => self::KEY, 'webhook_secret_hash' => self::HASH, ...$config],
            $transport,
        );
    }

    private static function ok(mixed $data): HttpResponse
    {
        return self::json(['status' => 'success', 'message' => 'ok', 'data' => $data]);
    }

    private static function failed(int $status, string $message): HttpResponse
    {
        return self::json(['status' => 'error', 'message' => $message, 'data' => null], $status);
    }

    private static function input(): CheckoutInput
    {
        return new CheckoutInput(
            reference: 'ord_001',
            amount: Money::kobo(1_250_050),
            customer: new Customer('buyer@example.com', 'Ada Obi', '08012345678'),
            callbackUrl: 'https://app.example.com/pay/return',
            description: 'Order 001',
            metadata: ['orderId' => 'ord_001'],
        );
    }

    /** @param array<string, mixed> $payload */
    private static function parse(array $payload): WebhookEvent
    {
        return self::pay()->webhooks->parse(json_encode($payload, JSON_THROW_ON_ERROR), ['verif-hash' => self::HASH]);
    }

    public function testTheKeyDecidesTestOrLiveAndBadSettingsFailAtStartUp(): void
    {
        self::assertSame(Environment::Test, self::pay()->environment());
        self::assertSame(Environment::Live, self::pay(config: ['secret_key' => 'FLWSECK-x'])->environment()); // gitleaks:allow
        self::fails(ErrorCode::AuthFailed, static fn () => self::pay(config: ['secret_key' => '']));
        self::fails(ErrorCode::InvalidInput, static fn () => self::pay(config: ['secret_key' => 'FLWPUBK_TEST-x']));
        self::fails(ErrorCode::InvalidInput, static fn () => self::pay(config: ['expect_environment' => 'live']));
        self::fails(ErrorCode::InvalidInput, static fn () => self::pay(config: ['webhook_secret_hash' => ' ']));
    }

    public function testCheckoutSendsNairaAsANumberWithTheBearerKey(): void
    {
        $link = 'https://checkout.flutterwave.com/v3/hosted/pay/abc123';
        $pay = self::pay(['POST /v3/payments' => self::ok(['link' => $link])], $transport);
        self::assertEquals(new Checkout($link, 'ord_001', null), $pay->checkout->create(self::input()));
        $call = $transport->calls[0];
        self::assertSame('https://api.flutterwave.com/v3/payments', $call->url);
        self::assertSame('Bearer ' . self::KEY, $call->headers['Authorization']);
        self::assertSame(
            '{"tx_ref":"ord_001","amount":12500.5,"currency":"NGN","redirect_url":"https://app.example.com/pay/return",'
            . '"customer":{"email":"buyer@example.com","name":"Ada Obi","phonenumber":"08012345678"},'
            . '"customizations":{"description":"Order 001"},"meta":{"orderId":"ord_001"}}',
            $call->body,
        );
    }

    public function testCheckoutErrors(): void
    {
        $pay = self::pay(['POST /v3/payments' => self::failed(503, 'Service unavailable')], $transport);
        self::fails(ErrorCode::ProviderUnavailable, static fn () => $pay->checkout->create(self::input()));
        self::assertCount(1, $transport->calls, 'checkout is never retried');

        $cases = [
            [self::failed(401, 'Invalid authorization key'), ErrorCode::AuthFailed, '/Invalid authorization key/'],
            [self::failed(400, 'Duplicate tx_ref'), ErrorCode::DuplicateReference, '/Duplicate/'],
            [self::ok([]), ErrorCode::ProviderError, '/no payment link/'],
        ];
        foreach ($cases as [$response, $code, $pattern]) {
            $pay = self::pay(['POST /v3/payments' => $response]);
            self::fails($code, static fn () => $pay->checkout->create(self::input()), $pattern);
        }
    }

    public function testVerifyMapsASuccessfulTransactionExactly(): void
    {
        $body = new HttpResponse(200, self::fixture('flutterwave/verify-successful.json'));
        $pay = self::pay([self::VERIFY => $body], $transport);
        $tx = $pay->transactions->verify('ord_001', Money::kobo(1_250_000));
        self::assertSame(['tx_ref' => 'ord_001'], RoutedTransport::query($transport->calls[0]));
        self::assertSame(TransactionStatus::Succeeded, $tx->status);
        self::assertSame(ProviderName::Flutterwave, $tx->provider);
        self::assertSame('4975363', $tx->providerReference);
        self::assertSame(1_250_000, $tx->amount->minor);
        self::assertSame(17_500, $tx->fees?->minor);
        self::assertSame('bank_transfer', $tx->channel);
        self::assertSame('2025-12-01T09:34:27.000Z', self::utc($tx->paidAt));
        self::assertEquals(new Payer('buyer@example.com', 'Ada Obi'), $tx->customer);
        self::assertSame(['orderId' => 'ord_001', 'originatorname' => 'ADA OBI'], $tx->metadata);
        self::assertNull($tx->failureReason);

        $short = $pay->transactions->verify('ord_001', Money::kobo(9_999_900));
        self::assertSame(TransactionStatus::Failed, $short->status);
        self::assertStringStartsWith('amount_mismatch', (string) $short->failureReason);
    }

    public function testStatusesMapSafelyAndAnOddFeeIsNotFatal(): void
    {
        $cases = ['successful' => 'succeeded', 'failed' => 'failed', 'cancelled' => 'abandoned', 'reversed' => 'reversed',
            'pending' => 'pending', 'success-pending-validation' => 'pending'];
        foreach ($cases as $status => $expected) {
            $tx = self::pay([self::VERIFY => self::ok([
                'id' => 1, 'tx_ref' => 'ord_001', 'amount' => 12500.55, 'app_fee' => 175.025, 'currency' => 'NGN',
                'status' => $status, 'processor_response' => 'Insufficient funds', 'created_at' => '2025-12-01T09:34:27.000Z',
            ])])->transactions->verify('ord_001');
            self::assertSame($expected, $tx->status->value, $status);
            self::assertSame(1_250_055, $tx->amount->minor);
            self::assertNull($tx->fees);
            self::assertSame($expected === 'failed' ? 'Insufficient funds' : null, $tx->failureReason);
            self::assertSame($expected !== 'succeeded', $tx->paidAt === null);
        }
    }

    public function testAnUnknownReferenceBecomesNotFound(): void
    {
        $pay = self::pay([self::VERIFY => self::failed(400, 'No transaction was found for this id')]);
        self::fails(ErrorCode::NotFound, static fn () => $pay->transactions->verify('ord_missing'));
    }

    public function testWebhooksNeedTheRightVerifHash(): void
    {
        $body = self::fixture('flutterwave/webhook-charge-completed.json');
        $event = self::pay()->webhooks->parse($body, ['Verif-Hash' => self::HASH]);
        self::assertSame('payment.succeeded', $event->type->value);
        self::assertSame('charge.completed:285959875', $event->id);
        self::assertSame('ord_001', $event->reference);
        self::assertSame('2025-12-01T19:17:04.000Z', self::utc($event->occurredAt));

        foreach ([[], ['verif-hash' => self::HASH . 'x'], ['verif-hash' => '']] as $headers) {
            self::fails(ErrorCode::InvalidSignature, static fn () => self::pay()->webhooks->parse($body, $headers));
        }
        $unset = self::pay(config: ['webhook_secret_hash' => null]);
        self::fails(ErrorCode::InvalidInput, static fn () => $unset->webhooks->parse($body, ['verif-hash' => '']), '/webhook_secret_hash/');
    }

    public function testChargeTransferAndRefundWebhooksMapByTheirStatus(): void
    {
        $type = static fn (string $event, array $data): string => self::parse(['event' => $event, 'data' => $data])->type->value;
        self::assertSame('payment.failed', $type('charge.completed', ['id' => 1, 'tx_ref' => 'a', 'status' => 'failed']));
        self::assertSame('unknown', $type('charge.completed', ['id' => 2, 'tx_ref' => 'a', 'status' => 'pending']));
        self::assertSame('payout.failed', $type('transfer.completed', ['id' => 4, 'reference' => 'p', 'status' => 'FAILED']));
        self::assertSame('refund.processed', $type('refund.completed', ['id' => 5, 'tx_ref' => 'a', 'status' => 'completed']));

        $payout = self::parse(['event' => 'transfer.completed', 'data' => ['id' => 3, 'reference' => 'payout_001', 'status' => 'SUCCESSFUL']]);
        self::assertSame(['payout.succeeded', 'payout_001'], [$payout->type->value, $payout->reference]);

        $other = self::parse(['event' => 'subscription.cancelled', 'data' => []]);
        self::assertSame('unknown', $other->type->value);
        self::assertMatchesRegularExpression('/^subscription\.cancelled:[0-9a-f]{24}$/', $other->id);
        self::fails(ErrorCode::ProviderError, static fn () => self::parse(['data' => []]));
    }

    public function testRawNeverCarriesTheReusableCardToken(): void
    {
        $data = [
            'id' => 1, 'tx_ref' => 'ord_001', 'amount' => 100, 'currency' => 'NGN', 'status' => 'successful',
            'card' => ['last_4digits' => '1111', 'token' => 'flw-t1nf-made-up'],
        ];
        $expected = ['last_4digits' => '1111', 'token' => '[redacted]'];

        $tx = self::pay([self::VERIFY => self::ok($data)])->transactions->verify('ord_001');
        self::assertSame($expected, $tx->raw['data']['card']);

        $event = self::parse(['event' => 'charge.completed', 'data' => $data]);
        self::assertSame($expected, $event->raw['data']['card']);
    }

    public function testBanksAndAccounts(): void
    {
        $pay = self::pay([
            'GET /v3/banks/NG' => self::ok([['id' => 1, 'code' => '058', 'name' => 'GTBank Plc'], ['id' => 2, 'code' => '', 'name' => 'Broken']]),
            'POST /v3/accounts/resolve' => self::ok(['account_number' => '0690000031', 'account_name' => 'Forrest Green']),
        ], $transport);
        self::assertEquals([new Bank('058', 'GTBank Plc')], $pay->banks->list());
        self::assertEquals(new ResolvedAccount('0690000031', 'Forrest Green', '044'), $pay->banks->resolveAccount('0690000031', '044'));
        self::assertSame('{"account_number":"0690000031","account_bank":"044"}', $transport->calls[1]->body);

        $missing = self::pay(['POST /v3/accounts/resolve' => self::failed(400, 'Sorry, recipient account could not be validated. Please try again')]);
        self::fails(ErrorCode::NotFound, static fn () => $missing->banks->resolveAccount('0690000031', '044'));
    }
}
