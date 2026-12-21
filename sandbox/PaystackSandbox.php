<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Sandbox;

use VinWorld\VinPay\Money;
use VinWorld\VinPay\VinPay;

// A restricted key (rk_test_) needs Transactions: Write for these calls.
final class PaystackSandbox extends SandboxTestCase
{
    private static function paystack(): VinPay
    {
        return self::pay([
            'provider' => 'paystack',
            'api_key' => self::env('PAYSTACK_TEST_API_KEY', 'PAYSTACK_TEST_SECRET_KEY'),
        ]);
    }

    public function testCheckoutThenVerifyTheUnpaidTransaction(): void
    {
        $pay = self::paystack();
        $reference = self::reference();
        $checkout = $pay->checkout->create(self::input($reference));
        self::assertStringStartsWith('https://checkout.paystack.com/', $checkout->paymentUrl);
        self::assertSame($reference, $checkout->reference);

        $tx = $pay->transactions->verify($reference, Money::kobo(10_050));
        self::assertContains($tx->status->value, ['pending', 'abandoned']);
        self::assertSame(10_050, $tx->amount->minor);
        self::assertSame('vinpay-php sandbox test', $tx->metadata['source'] ?? null);

        self::assertSame('duplicate_reference', self::outcome(static fn () => $pay->checkout->create(self::input($reference))));
        self::assertSame('not_found', self::outcome(static fn () => $pay->transactions->verify(self::reference('missing'))));
    }

    public function testBankList(): void
    {
        self::assertBankList(self::paystack());
    }
}
