<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Sandbox;

use PHPUnit\Framework\TestCase;
use VinWorld\VinPay\Data\CheckoutInput;
use VinWorld\VinPay\Data\Customer;
use VinWorld\VinPay\Environment;
use VinWorld\VinPay\Money;
use VinWorld\VinPay\VinPay;
use VinWorld\VinPay\VinPayException;

/** Real calls to a provider's test mode. A live key fails before any request is sent. */
abstract class SandboxTestCase extends TestCase
{
    /** The first of these environment variables that is set; the test is skipped when none is. */
    protected static function env(string ...$names): string
    {
        foreach ($names as $name) {
            $value = getenv($name);
            if ($value !== false && trim($value) !== '') {
                return $value;
            }
        }
        self::markTestSkipped("set {$names[0]} to run this sandbox test");
    }

    /** @param array<string, mixed> $config */
    protected static function pay(#[\SensitiveParameter] array $config): VinPay
    {
        return VinPay::create([...$config, 'expect_environment' => Environment::Test]);
    }

    protected static function reference(string $kind = 'sandbox'): string
    {
        return "vinpay_{$kind}_" . bin2hex(random_bytes(16));
    }

    /** N100.50: also checks that kobo survive the naira conversion. */
    protected static function input(string $reference): CheckoutInput
    {
        return new CheckoutInput(
            reference: $reference,
            amount: Money::kobo(10_050),
            customer: new Customer('sandbox@vintechworld.com', 'VinPay Sandbox'),
            callbackUrl: 'https://vintechworld.com/vinpay/sandbox-return',
            metadata: ['source' => 'vinpay-php sandbox test'],
        );
    }

    protected static function assertBankList(VinPay $pay): void
    {
        $codes = array_column($pay->banks->list(), 'code');
        self::assertGreaterThan(20, count($codes));
        self::assertContains('058', $codes, 'GTBank (058) missing');
        self::note('banks', (string) count($codes));
    }

    /** Runs a call and names its outcome: a VinPay error code, or "ok". */
    protected static function outcome(callable $call): string
    {
        try {
            $call();

            return 'ok';
        } catch (VinPayException $error) {
            self::note('provider answered', "{$error->errorCode->value} ({$error->status}): {$error->getMessage()}");

            return $error->errorCode->value;
        }
    }

    protected static function note(string $what, string $value): void
    {
        fwrite(STDERR, "\n  {$what} -> {$value}");
    }
}
