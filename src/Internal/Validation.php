<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Internal;

use VinWorld\VinPay\Data\CheckoutInput;
use VinWorld\VinPay\VinPayException;

/** @internal */
final class Validation
{
    // Paystack, Flutterwave and Monnify all accept these characters in a merchant reference.
    // The D modifier matters: without it PHP's $ also matches before a trailing newline.
    private const REFERENCE = '/^[A-Za-z0-9._=-]{1,100}$/D';
    // Lookups also take references the provider generated, such as Monnify's "MNFY|04|...|000170",
    // which reserved-account deposits carry as their payment reference.
    private const LOOKUP_REFERENCE = '/^[A-Za-z0-9._=|-]{1,100}$/D';
    private const EMAIL = '/^[^\s@]+@[^\s@]+\.[^\s@]+$/D';
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '[::1]'];
    private const MAX_METADATA_KEYS = 50;

    public static function lookupReference(string $reference): void
    {
        if (preg_match(self::LOOKUP_REFERENCE, $reference) !== 1) {
            throw VinPayException::invalidInput(
                'reference must be 1 to 100 characters of letters, digits, ".", "_", "=", "-" or "|"',
            );
        }
    }

    public static function checkout(CheckoutInput $input): void
    {
        if (preg_match(self::REFERENCE, $input->reference) !== 1) {
            throw VinPayException::invalidInput(
                'reference must be 1 to 100 characters of letters, digits, ".", "_", "=" or "-"',
            );
        }
        if ($input->amount->minor === 0) {
            throw VinPayException::invalidInput('amount must be greater than zero');
        }
        if (preg_match(self::EMAIL, $input->customer->email) !== 1) {
            throw VinPayException::invalidInput('customer email must be a valid email address');
        }
        self::maxLength($input->customer->name, 'customer name', 200);
        self::maxLength($input->customer->phone, 'customer phone', 20);
        self::maxLength($input->description, 'description', 500);
        self::callbackUrl($input->callbackUrl);
        self::metadata($input->metadata);
    }

    public static function accountLookup(string $accountNumber, string $bankCode): void
    {
        if (preg_match('/^\d{10}$/D', $accountNumber) !== 1) {
            throw VinPayException::invalidInput('accountNumber must be a 10-digit NUBAN account number');
        }
        if (preg_match('/^\d{3,6}$/D', $bankCode) !== 1) {
            throw VinPayException::invalidInput('bankCode must be a CBN bank code of 3 to 6 digits');
        }
    }

    private static function callbackUrl(string $value): void
    {
        self::secureUrl($value, 'callbackUrl');
    }

    /** Your key travels on every request, so the API host must be encrypted too. */
    public static function baseUrl(string $value): void
    {
        self::secureUrl($value, 'baseUrl');
    }

    private static function secureUrl(string $value, string $field): void
    {
        $url = preg_match('/[\s\\\\[:cntrl:]]/', $value) === 1 ? false : parse_url($value);
        if ($url === false || !isset($url['scheme'], $url['host'])) {
            throw VinPayException::invalidInput("{$field} must be an absolute URL");
        }
        $scheme = strtolower($url['scheme']);
        $local = in_array(strtolower($url['host']), self::LOCAL_HOSTS, true);
        if ($scheme !== 'https' && !($scheme === 'http' && $local)) {
            throw VinPayException::invalidInput("{$field} must use https (http is allowed only for localhost)");
        }
    }

    /** @param array<array-key, mixed> $metadata */
    private static function metadata(array $metadata): void
    {
        if (count($metadata) > self::MAX_METADATA_KEYS) {
            throw VinPayException::invalidInput('metadata may hold at most ' . self::MAX_METADATA_KEYS . ' keys');
        }
        foreach ($metadata as $key => $entry) {
            if (!is_string($entry) && !is_bool($entry) && !is_int($entry) && !(is_float($entry) && is_finite($entry))) {
                throw VinPayException::invalidInput("metadata.{$key} must be a string, a finite number or a boolean");
            }
        }
    }

    private static function maxLength(?string $value, string $field, int $max): void
    {
        if ($value !== null && mb_strlen($value, 'UTF-8') > $max) {
            throw VinPayException::invalidInput("{$field} must be at most {$max} characters");
        }
    }
}
