<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Internal;

use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\VinPayException;

/** @internal */
final class Errors
{
    /**
     * Providers report duplicates and failed lookups as a plain 400 or 422 with a message. When
     * the message matches, the same failure is returned under a more precise code.
     *
     * @param list<int>|null $statuses Only these HTTP statuses, or any when null.
     */
    public static function recode(
        VinPayException $error,
        ErrorCode $code,
        string $pattern,
        ?array $statuses = null,
    ): VinPayException {
        $matches = $error->errorCode === ErrorCode::ProviderError
            && ($statuses === null || in_array($error->status, $statuses, true))
            && preg_match($pattern, $error->getMessage()) === 1;

        return $matches
            ? new VinPayException($code, $error->getMessage(), $error->provider, $error->status, $error)
            : $error;
    }
}
