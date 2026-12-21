<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Providers\Paystack;

use JsonException;
use VinWorld\VinPay\Currency;
use VinWorld\VinPay\Data\EventType;
use VinWorld\VinPay\Data\Payer;
use VinWorld\VinPay\Data\Transaction;
use VinWorld\VinPay\Data\TransactionStatus;
use VinWorld\VinPay\Data\WebhookEvent;
use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\Internal\Dates;
use VinWorld\VinPay\Internal\Json;
use VinWorld\VinPay\Internal\Payload;
use VinWorld\VinPay\Money;
use VinWorld\VinPay\ProviderName;
use VinWorld\VinPay\VinPayException;

/** @internal */
final class Mapping
{
    // Together with your key it can charge the card again.
    private const CARD_TOKEN = 'authorization_code';

    public static function transaction(Payload $data, Payload $response): Transaction
    {
        $currency = Currency::tryFrom($data->text('currency') ?? '') ?? throw new VinPayException(
            ErrorCode::ProviderError,
            'Paystack returned an unsupported currency: ' . ($data->text('currency') ?? 'none'),
            ProviderName::Paystack,
        );
        $status = self::status($data->text('status'));
        $customer = $data->child('customer');
        $names = array_filter(
            [$customer->text('first_name'), $customer->text('last_name')],
            static fn (?string $part): bool => $part !== null && trim($part) !== '',
        );
        $fees = $data->amount('fees');

        return new Transaction(
            reference: $data->id('reference') ?? '',
            providerReference: $data->id('id'),
            provider: ProviderName::Paystack,
            status: $status,
            amount: Money::fromMinor($data->amount('amount') ?? '', $currency),
            fees: $fees === null ? null : Money::fromMinor($fees, $currency),
            channel: $data->text('channel'),
            paidAt: $status === TransactionStatus::Succeeded
                ? Dates::iso($data->text('paid_at') ?? $data->text('paidAt'))
                : null,
            customer: new Payer($customer->text('email'), $names === [] ? null : implode(' ', $names)),
            metadata: self::metadata($data),
            failureReason: $status === TransactionStatus::Failed ? ($data->text('gateway_response') ?? 'failed') : null,
            raw: Payload::redact($response->data, self::CARD_TOKEN),
        );
    }

    /** `$bodyDigest` names events whose data has no id, such as Paystack's `ping`. */
    public static function event(Payload $body, string $bodyDigest): WebhookEvent
    {
        $event = $body->text('event') ?? '';
        if ($event === '') {
            throw new VinPayException(
                ErrorCode::ProviderError,
                'Paystack webhook has no event name',
                ProviderName::Paystack,
            );
        }
        $data = $body->child('data');
        // The body carries no event id; the event name plus the object id identifies a delivery,
        // and stays the same when Paystack retries or resends it.
        $objectId = $data->id('id') ?? $data->id('reference') ?? $data->id('transfer_code') ?? $bodyDigest;

        return new WebhookEvent(
            id: "{$event}:{$objectId}",
            type: self::eventType($event),
            reference: $data->text('reference'),
            provider: ProviderName::Paystack,
            occurredAt: Dates::iso(
                $data->text('paid_at') ?? $data->text('paidAt') ?? $data->text('updated_at') ?? $data->text('created_at'),
            ),
            raw: Payload::redact($body->data, self::CARD_TOKEN),
        );
    }

    // Paystack also reports in-flight states (ongoing, pending, processing, queued, send_otp...).
    // Anything not listed here is still in flight, so it maps to pending, never to succeeded.
    private static function status(?string $status): TransactionStatus
    {
        return match ($status) {
            'success' => TransactionStatus::Succeeded,
            'failed' => TransactionStatus::Failed,
            'abandoned' => TransactionStatus::Abandoned,
            'reversed' => TransactionStatus::Reversed,
            default => TransactionStatus::Pending,
        };
    }

    private static function eventType(string $event): EventType
    {
        return match ($event) {
            'charge.success' => EventType::PaymentSucceeded,
            'charge.failed' => EventType::PaymentFailed,
            'transfer.success' => EventType::PayoutSucceeded,
            'transfer.failed', 'transfer.reversed' => EventType::PayoutFailed,
            'refund.processed' => EventType::RefundProcessed,
            default => EventType::Unknown,
        };
    }

    /**
     * Paystack returns metadata as an object, a JSON string or "".
     *
     * @return array<array-key, string|int|float|bool>
     */
    private static function metadata(Payload $data): array
    {
        $text = $data->text('metadata');
        if ($text === null) {
            return $data->metadata('metadata');
        }
        try {
            return (new Payload(['metadata' => Json::decode($text)]))->metadata('metadata');
        } catch (JsonException) {
            return [];
        }
    }
}
