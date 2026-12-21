<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Data;

use DateTimeImmutable;
use VinWorld\VinPay\ProviderName;

final readonly class WebhookEvent
{
    /**
     * @param string $id Stable across resends. Store events under a unique key of provider + id.
     * @param string|null $reference Your payment reference, when the event carries one.
     * @param DateTimeImmutable|null $occurredAt In UTC.
     * @param array<array-key, mixed> $raw The parsed body with card tokens hidden, so unknown events lose nothing.
     */
    public function __construct(
        public string $id,
        public EventType $type,
        public ?string $reference,
        public ProviderName $provider,
        public ?DateTimeImmutable $occurredAt,
        public array $raw,
    ) {
    }
}
