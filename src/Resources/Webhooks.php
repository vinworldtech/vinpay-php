<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Resources;

use VinWorld\VinPay\Data\WebhookEvent;
use VinWorld\VinPay\PaymentProvider;
use VinWorld\VinPay\VinPayException;

final readonly class Webhooks
{
    /** @internal */
    public function __construct(private PaymentProvider $adapter)
    {
    }

    /**
     * Verifies the signature, then reads the event.
     *
     * @param string $rawBody The request body exactly as received (`$request->getContent()` in Laravel).
     * @param iterable<mixed, mixed> $headers `$request->headers`, getallheaders() or PSR-7 getHeaders().
     */
    public function parse(mixed $rawBody, iterable $headers): WebhookEvent
    {
        if (!is_string($rawBody)) {
            throw VinPayException::invalidInput(
                'Pass the raw request body as a string, not parsed JSON: '
                . 'signatures are computed over the exact bytes the provider sent',
            );
        }

        return $this->adapter->parseWebhook($rawBody, $headers);
    }
}
