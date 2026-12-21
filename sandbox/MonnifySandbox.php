<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Sandbox;

use VinWorld\VinPay\Money;
use VinWorld\VinPay\VinPay;

final class MonnifySandbox extends SandboxTestCase
{
    private static function monnify(): VinPay
    {
        return self::pay([
            'provider' => 'monnify',
            'api_key' => self::env('MONNIFY_TEST_API_KEY', 'MONNIFY_API_KEY'),
            'secret_key' => self::env('MONNIFY_TEST_SECRET_KEY', 'MONNIFY_SECRET_KEY'),
            'contract_code' => self::env('MONNIFY_TEST_CONTRACT_CODE', 'MONNIFY_CONTRACT_CODE'),
        ]);
    }

    public function testCheckoutThenVerifyTheUnpaidTransaction(): void
    {
        $pay = self::monnify();
        $reference = self::reference();
        $checkout = $pay->checkout->create(self::input($reference));
        self::assertStringStartsWith('https://sandbox.sdk.monnify.com/', $checkout->paymentUrl);
        self::assertNotNull($checkout->providerReference);

        $tx = $pay->transactions->verify($reference, Money::kobo(10_050));
        self::assertContains($tx->status->value, ['pending', 'abandoned']);
        // Monnify reports 0.00 until the customer pays.
        self::assertSame(0, $tx->amount->minor);
        self::assertSame($checkout->providerReference, $tx->providerReference);
        self::assertSame(['source' => 'vinpay-php sandbox test'], $tx->metadata);

        self::assertSame('duplicate_reference', self::outcome(static fn () => $pay->checkout->create(self::input($reference))));
        self::assertSame('not_found', self::outcome(static fn () => $pay->transactions->verify(self::reference('missing'))));
    }

    public function testBankList(): void
    {
        self::assertBankList(self::monnify());
    }
}
