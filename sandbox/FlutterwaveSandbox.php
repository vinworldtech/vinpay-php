<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Sandbox;

use VinWorld\VinPay\VinPay;

final class FlutterwaveSandbox extends SandboxTestCase
{
    private static function flutterwave(): VinPay
    {
        return self::pay([
            'provider' => 'flutterwave',
            'secret_key' => self::env('FLUTTERWAVE_TEST_SECRET_KEY', 'FLUTTERWAVE_SECRET_KEY'),
        ]);
    }

    public function testCheckoutThenVerifyTheUnpaidPayment(): void
    {
        $pay = self::flutterwave();
        $reference = self::reference();
        $checkout = $pay->checkout->create(self::input($reference));
        self::assertMatchesRegularExpression('#^https://[a-z0-9.-]*flutterwave\.com/#', $checkout->paymentUrl);
        self::assertSame($reference, $checkout->reference);

        // Flutterwave knows the reference only once the customer starts paying.
        self::assertSame('not_found', self::outcome(static fn () => $pay->transactions->verify($reference)));
        self::note('reused reference', self::outcome(static fn () => $pay->checkout->create(self::input($reference))));
        self::assertSame('not_found', self::outcome(static fn () => $pay->transactions->verify(self::reference('missing'))));
    }

    public function testBankListAndAccountResolve(): void
    {
        $pay = self::flutterwave();
        self::assertBankList($pay);
        // Flutterwave's documented test account.
        self::note('resolve', self::outcome(static fn () => $pay->banks->resolveAccount('0690000031', '044')));
    }
}
