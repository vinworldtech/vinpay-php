<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Internal;

/** @internal */
final class Headers
{
    /**
     * Case-insensitive lookup. Works with getallheaders(), PSR-7 getHeaders() and Laravel or
     * Symfony's `$request->headers`.
     *
     * @param iterable<mixed, mixed> $headers
     */
    public static function get(iterable $headers, string $name): ?string
    {
        foreach ($headers as $key => $value) {
            if (is_string($key) && strcasecmp($key, $name) === 0) {
                $value = is_array($value) ? ($value[0] ?? null) : $value;

                return is_string($value) ? $value : null;
            }
        }

        return null;
    }
}
