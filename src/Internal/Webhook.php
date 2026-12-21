<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Internal;

use JsonException;
use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\ProviderName;
use VinWorld\VinPay\VinPayException;

/** @internal */
final class Webhook
{
    /** Decodes a body whose signature has already been checked. */
    public static function decode(string $rawBody, ProviderName $provider): Payload
    {
        $cause = null;
        try {
            $body = Json::decode($rawBody);
        } catch (JsonException $cause) {
            $body = null;
        }
        if (!is_array($body)) {
            throw new VinPayException(
                ErrorCode::ProviderError,
                "The {$provider->value} webhook body is not a JSON object",
                $provider,
                previous: $cause,
            );
        }

        return new Payload($body);
    }

    /** Names events that carry no id, so every event still gets a stable one. */
    public static function digest(string $rawBody): string
    {
        return substr(hash('sha256', $rawBody), 0, 24);
    }
}
