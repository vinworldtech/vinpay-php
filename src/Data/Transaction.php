<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Data;

use DateTimeImmutable;
use VinWorld\VinPay\Money;
use VinWorld\VinPay\ProviderName;

final readonly class Transaction
{
    /**
     * @param DateTimeImmutable|null $paidAt In UTC.
     * @param array<array-key, string|int|float|bool> $metadata
     * @param string|null $failureReason Set when the payment failed, or when VinPay marked it
     *                                   failed (for example on an amount mismatch).
     * @param array<array-key, mixed> $raw The provider's response with card tokens hidden. Never contains your keys.
     */
    public function __construct(
        public string $reference,
        public ?string $providerReference,
        public ProviderName $provider,
        public TransactionStatus $status,
        public Money $amount,
        public ?Money $fees,
        public ?string $channel,
        public ?DateTimeImmutable $paidAt,
        public Payer $customer,
        public array $metadata,
        public ?string $failureReason,
        public array $raw,
    ) {
    }

    public function succeeded(): bool
    {
        return $this->status === TransactionStatus::Succeeded;
    }

    /** @internal */
    public function failedBecause(string $reason): self
    {
        return new self(
            $this->reference,
            $this->providerReference,
            $this->provider,
            TransactionStatus::Failed,
            $this->amount,
            $this->fees,
            $this->channel,
            $this->paidAt,
            $this->customer,
            $this->metadata,
            $reason,
            $this->raw,
        );
    }
}
