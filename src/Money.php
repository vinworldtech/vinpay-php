<?php

declare(strict_types=1);

namespace VinWorld\VinPay;

/** An amount in minor units (kobo for NGN). Always an int, never a float. */
final readonly class Money
{
    private const MINOR_DIGITS = 2;
    // Longest digit strings that always fit a 64-bit int.
    private const MAX_WHOLE_DIGITS = 16;
    private const MAX_MINOR_DIGITS = 18;

    public int $minor;

    /**
     * Accepts zero (a fee can be zero). Checkout amounts are checked for > 0 separately.
     *
     * `$minor` is untyped at runtime on purpose: in a file without strict_types PHP would
     * otherwise cut 12500.5 down to 12500 instead of refusing it.
     *
     * @param int $minor
     */
    public function __construct(mixed $minor, public Currency $currency = Currency::NGN)
    {
        if (!is_int($minor)) {
            throw VinPayException::invalidInput(sprintf(
                'Money takes an integer in minor units (kobo), for example 1250000; got %s',
                get_debug_type($minor),
            ));
        }
        if ($minor < 0) {
            throw VinPayException::invalidInput('Money must not be negative');
        }
        $this->minor = $minor;
    }

    /**
     * NGN 12,500.00 is `Money::kobo(1_250_000)`.
     *
     * @param int $minor
     */
    public static function kobo(mixed $minor): self
    {
        return new self($minor);
    }

    public function equals(self $other): bool
    {
        return $this == $other;
    }

    /** 1250050 NGN -> "12500.50". */
    public function toMajorString(): string
    {
        return sprintf('%d.%02d', intdiv($this->minor, 100), $this->minor % 100);
    }

    /**
     * Reads a major-unit amount from a provider ("12500.5" or 12500.5) without floating-point
     * arithmetic. Extra decimal places are accepted only when they are zeros.
     */
    public static function fromMajor(string|int|float $value, Currency $currency = Currency::NGN): self
    {
        $text = self::plainNumber($value);
        if (preg_match('/^(\d+)(?:\.(\d+))?$/D', $text, $match) !== 1) {
            throw self::unreadable($text);
        }
        $whole = ltrim($match[1], '0');
        $fraction = $match[2] ?? '';
        if (strlen($whole) > self::MAX_WHOLE_DIGITS || trim(substr($fraction, self::MINOR_DIGITS), '0') !== '') {
            throw self::unreadable($text);
        }

        return new self((int) ($whole . str_pad(substr($fraction, 0, self::MINOR_DIGITS), self::MINOR_DIGITS, '0')), $currency);
    }

    /** Reads a minor-unit amount from a provider (Paystack sends kobo as an integer). */
    public static function fromMinor(string|int|float $value, Currency $currency = Currency::NGN): self
    {
        $text = self::plainNumber($value);
        if (preg_match('/^\d+$/D', $text) !== 1 || strlen(ltrim($text, '0')) > self::MAX_MINOR_DIGITS) {
            throw self::unreadable($text);
        }

        return new self((int) $text, $currency);
    }

    /** The shortest text that reads back as the same number, whatever the ini settings say. */
    private static function plainNumber(string|int|float $value): string
    {
        return is_float($value) ? Internal\Json::floatText($value) : trim((string) $value);
    }

    private static function unreadable(string $text): VinPayException
    {
        return new VinPayException(ErrorCode::ProviderError, "The provider returned an unreadable amount: \"{$text}\"");
    }
}
