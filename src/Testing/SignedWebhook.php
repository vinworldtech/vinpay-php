<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Testing;

final readonly class SignedWebhook
{
    /** @param array<string, string> $headers */
    public function __construct(public string $body, public array $headers)
    {
    }
}
