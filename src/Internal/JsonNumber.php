<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Internal;

use VinWorld\VinPay\Money;
use VinWorld\VinPay\VinPayException;

/**
 * A number written into JSON exactly as given, never passing through a float.
 *
 * @internal
 */
final readonly class JsonNumber
{
    // Providers read the amount as a double; above this one it could change on their side.
    private const MAX_SAFE_INTEGER = 9_007_199_254_740_991;

    public function __construct(public string $text)
    {
    }

    /** Naira as Flutterwave and Monnify take it: 10050 kobo -> 100.5. */
    public static function naira(Money $amount, string $providerLabel): self
    {
        if ($amount->minor > self::MAX_SAFE_INTEGER) {
            throw VinPayException::invalidInput("amount is too large to send to {$providerLabel}");
        }

        return new self(rtrim(rtrim($amount->toMajorString(), '0'), '.'));
    }
}
