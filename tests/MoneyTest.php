<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Tests;

use VinWorld\VinPay\Currency;
use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\Internal\Json;
use VinWorld\VinPay\Internal\JsonNumber;
use VinWorld\VinPay\Money;

final class MoneyTest extends TestCase
{
    public function testBuildsAValueInKobo(): void
    {
        $money = Money::kobo(1_250_000);
        self::assertSame(1_250_000, $money->minor);
        self::assertSame(Currency::NGN, $money->currency);
        self::assertSame(0, Money::kobo(0)->minor);
    }

    public function testRefusesFloatsStringsAndNegatives(): void
    {
        foreach ([12500.5, 1250000.0, '1250000', null, true, -1] as $bad) {
            self::fails(ErrorCode::InvalidInput, static fn () => Money::kobo($bad), label: var_export($bad, true));
        }
    }

    public function testFloatsAreRefusedEvenWhenTheCallerHasNoStrictTypes(): void
    {
        $weak = require __DIR__ . '/Support/weak-kobo.php';
        self::fails(ErrorCode::InvalidInput, static fn () => $weak(12500.5));
        self::fails(ErrorCode::InvalidInput, static fn () => $weak('1250000'));
    }

    public function testToMajorStringPadsKobo(): void
    {
        self::assertSame('12500.50', Money::kobo(1_250_050)->toMajorString());
        self::assertSame('0.05', Money::kobo(5)->toMajorString());
        self::assertSame('0.00', Money::kobo(0)->toMajorString());
    }

    public function testFromMajorReadsWithoutFloatArithmetic(): void
    {
        $cases = [
            ['12500.5', 1_250_050], [12500.5, 1_250_050], ['100', 10_000], [100, 10_000], [100.0, 10_000],
            ['0.07', 7], ['19.990', 1_999], [19.99, 1_999], [' 42.10 ', 4_210], [1.1, 110], [0.29, 29],
            [1234567890123.45, 123_456_789_012_345], ['0', 0], ['0.00', 0], ['9999999999999999.99', 999_999_999_999_999_999],
        ];
        foreach ($cases as [$value, $minor]) {
            self::assertSame($minor, Money::fromMajor($value)->minor, var_export($value, true));
        }
    }

    public function testFromMajorRefusesAmountsItCannotReadExactly(): void
    {
        $bad = ['1.234', '-5', 'abc', '', '1e3', "5\n5", '.5', '5.', 0.1 + 0.2, -1, -1.5, NAN, INF, 1e20, '10000000000000000000'];
        foreach ($bad as $value) {
            self::fails(ErrorCode::ProviderError, static fn () => Money::fromMajor($value), label: var_export($value, true));
        }
    }

    public function testFromMinorReadsIntegersOnly(): void
    {
        self::assertSame(1_250_000, Money::fromMinor(1_250_000)->minor);
        self::assertSame(1_250_000, Money::fromMinor(1_250_000.0)->minor);
        self::assertSame(500, Money::fromMinor('500')->minor);
        foreach ([12.5, '-3', -3, '', '99999999999999999999'] as $value) {
            self::fails(ErrorCode::ProviderError, static fn () => Money::fromMinor($value), label: var_export($value, true));
        }
    }

    public function testFloatsAreReadAndWrittenTheSameUnderAnyPrecisionSetting(): void
    {
        $old = [ini_get('precision'), ini_get('serialize_precision')];
        try {
            foreach ([['14', '-1'], ['3', '17'], ['17', '100'], ['5', '5']] as [$precision, $serialize]) {
                ini_set('precision', $precision);
                ini_set('serialize_precision', $serialize);
                self::assertSame(1_250_055, Money::fromMajor(12500.55)->minor);
                self::assertSame(1_250_055, Money::fromMajor(json_decode('12500.55'))->minor);
                self::assertSame(
                    '{"a":100.5,"b":100.1,"c":100,"d":0.07,"m":{"rate":1.1}}',
                    Json::encode([
                        'a' => JsonNumber::naira(Money::kobo(10_050), 'X'),
                        'b' => JsonNumber::naira(Money::kobo(10_010), 'X'),
                        'c' => JsonNumber::naira(Money::kobo(10_000), 'X'),
                        'd' => JsonNumber::naira(Money::kobo(7), 'X'),
                        'm' => ['rate' => 1.1],
                    ]),
                );
            }
        } finally {
            ini_set('precision', (string) $old[0]);
            ini_set('serialize_precision', (string) $old[1]);
        }
    }

    public function testNairaDropsOnlyTrailingZeroKobo(): void
    {
        foreach ([1_000_000 => '10000', 1_000_010 => '10000.1', 1_000_001 => '10000.01'] as $kobo => $text) {
            self::assertSame($text, JsonNumber::naira(Money::kobo($kobo), 'X')->text);
        }
        self::fails(ErrorCode::InvalidInput, static fn () => JsonNumber::naira(Money::kobo(PHP_INT_MAX), 'X'), '/too large/');
    }

    public function testInvalidUtf8IsAClearInputError(): void
    {
        self::fails(ErrorCode::InvalidInput, static fn () => Json::encode(['name' => "\xB1\x31"]), '/UTF-8/');
    }
}
