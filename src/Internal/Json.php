<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Internal;

use JsonException;
use VinWorld\VinPay\VinPayException;

/** @internal */
final class Json
{
    /**
     * Encodes a request body. PHP writes floats according to the `serialize_precision` ini
     * setting, which can turn 100.1 into 100.09999999999999, so every number with decimals is
     * swapped for a one-off token and its exact text is put back after encoding.
     *
     * @param array<string, mixed> $body
     */
    public static function encode(array $body): string
    {
        $prefix = bin2hex(random_bytes(16));
        $numbers = [];
        try {
            $json = json_encode(
                self::withTokens($body, $prefix, $numbers),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $cause) {
            throw VinPayException::invalidInput("The request could not be written as JSON: {$cause->getMessage()}");
        }

        return $numbers === [] ? $json : strtr($json, $numbers);
    }

    /**
     * Objects become arrays. Integers too big for PHP stay strings instead of losing digits.
     *
     * @throws JsonException
     */
    public static function decode(string $json): mixed
    {
        return json_decode($json, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    /** Shortest text that reads back as the same float, independent of ini settings and locale. */
    public static function floatText(float $value): string
    {
        return sprintf('%.*H', -1, $value);
    }

    /** @param array<string, string> $numbers */
    private static function withTokens(mixed $value, string $prefix, array &$numbers): mixed
    {
        if (is_float($value) && is_finite($value)) {
            $value = new JsonNumber(self::floatText($value));
        }
        if ($value instanceof JsonNumber) {
            $token = $prefix . '-' . count($numbers) . '-';
            $numbers["\"{$token}\""] = $value->text;

            return $token;
        }
        if (is_array($value)) {
            foreach ($value as $key => $entry) {
                $value[$key] = self::withTokens($entry, $prefix, $numbers);
            }
        }

        // An object marks a map, so that an empty one is written as {} and not [].
        return $value instanceof \stdClass
            ? (object) self::withTokens((array) $value, $prefix, $numbers)
            : $value;
    }
}
