<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Tests;

use VinWorld\VinPay\Environment;
use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\ProviderName;

final class EnvironmentTest extends TestCase
{
    public function testTheKeyDecidesTheEnvironmentForEveryProvider(): void
    {
        $cases = [
            [ProviderName::Paystack, 'sk_test_abc', Environment::Test],
            [ProviderName::Paystack, 'sk_live_abc', Environment::Live],
            [ProviderName::Paystack, 'rk_test_abc', Environment::Test],
            [ProviderName::Paystack, 'rk_live_abc', Environment::Live],
            [ProviderName::Paystack, "  sk_live_abc\n", Environment::Live],
            [ProviderName::Flutterwave, 'FLWSECK_TEST-abc-X', Environment::Test],
            [ProviderName::Flutterwave, 'FLWSECK-abc-X', Environment::Live],
            [ProviderName::Monnify, 'MK_TEST_ABC', Environment::Test],
            [ProviderName::Monnify, 'MK_PROD_ABC', Environment::Live],
        ];
        foreach ($cases as [$provider, $key, $expected]) {
            self::assertSame($expected, Environment::fromKey($provider, $key));
        }
    }

    public function testAMissingKeyIsAnAuthErrorNeverASilentFallback(): void
    {
        foreach ([null, '', '   '] as $key) {
            self::fails(ErrorCode::AuthFailed, static fn () => Environment::fromKey(ProviderName::Paystack, $key));
        }
    }

    public function testAKeyForTheWrongProviderIsRefusedWithoutShowingIt(): void
    {
        self::fails(ErrorCode::InvalidInput, static fn () => Environment::fromKey(ProviderName::Paystack, 'FLWSECK-abc'));
        self::fails(ErrorCode::InvalidInput, static fn () => Environment::fromKey(ProviderName::Monnify, 'sk_live_abc'));
        $error = self::fails(ErrorCode::InvalidInput, static fn () => Environment::fromKey(ProviderName::Paystack, 'pk_live_secretvalue'));
        self::assertStringNotContainsString('secretvalue', $error->getMessage());
    }

    public function testTheExpectedEnvironmentGuardsAgainstATestKeyInProduction(): void
    {
        Environment::Live->assertExpected(ProviderName::Paystack, Environment::Live);
        Environment::Test->assertExpected(ProviderName::Paystack, null);
        self::fails(
            ErrorCode::InvalidInput,
            static fn () => Environment::Test->assertExpected(ProviderName::Paystack, Environment::Live),
        );
    }
}
