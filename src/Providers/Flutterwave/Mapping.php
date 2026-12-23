<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Providers\Flutterwave;

use VinWorld\VinPay\Currency;
use VinWorld\VinPay\Data\Bank;
use VinWorld\VinPay\Data\EventType;
use VinWorld\VinPay\Data\Payer;
use VinWorld\VinPay\Data\Transaction;
use VinWorld\VinPay\Data\TransactionStatus;
use VinWorld\VinPay\Data\WebhookEvent;
use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\Internal\Dates;
use VinWorld\VinPay\Internal\Payload;
use VinWorld\VinPay\Money;
use VinWorld\VinPay\ProviderName;
use VinWorld\VinPay\VinPayException;

/** @internal */
final class Mapping
{
    /** `data.card.token`, which Flutterwave's tokenized charges accept. */
    private const CARD_TOKEN = 'token';

    public static function transaction(Payload $data, Payload $response): Transaction
    {
        $currency = Currency::tryFrom($data->text('currency') ?? '') ?? throw new VinPayException(
            ErrorCode::ProviderError,
            'Flutterwave returned an unsupported currency: ' . ($data->text('currency') ?? 'none'),
            ProviderName::Flutterwave,
        );
        $status = self::status($data->text('status'));
        $customer = $data->child('customer');

        return new Transaction(
            reference: $data->id('tx_ref') ?? '',
            providerReference: $data->id('id'),
            provider: ProviderName::Flutterwave,
            status: $status,
            // `amount` is what the order asked for; charged_amount can include fees passed to the payer.
            amount: Money::fromMajor($data->amount('amount') ?? '', $currency),
            fees: self::fee($data->amount('app_fee'), $currency),
            channel: $data->text('payment_type'),
            paidAt: $status === TransactionStatus::Succeeded ? Dates::iso($data->text('created_at')) : null,
            customer: new Payer($customer->text('email'), $customer->text('name')),
            metadata: $data->metadata('meta'),
            failureReason: $status === TransactionStatus::Failed ? ($data->text('processor_response') ?? 'failed') : null,
            raw: Payload::redact($response->data, self::CARD_TOKEN),
        );
    }

    public static function event(Payload $body, string $bodyDigest): WebhookEvent
    {
        $event = $body->text('event') ?? '';
        if ($event === '') {
            throw new VinPayException(
                ErrorCode::ProviderError,
                'Flutterwave webhook has no event name',
                ProviderName::Flutterwave,
            );
        }
        $data = $body->child('data');
        // Charges carry your reference as tx_ref, transfers as reference.
        $reference = $data->text('tx_ref') ?? $data->text('reference') ?? '';
        // Flutterwave's transaction id stays the same when the webhook is retried.
        $objectId = $data->id('id') ?? $reference;

        return new WebhookEvent(
            id: $event . ':' . ($objectId === '' ? $bodyDigest : $objectId),
            type: self::eventType($event, strtolower($data->text('status') ?? '')),
            reference: $reference === '' ? null : $reference,
            provider: ProviderName::Flutterwave,
            occurredAt: Dates::iso($data->text('created_at')),
            raw: Payload::redact($body->data, self::CARD_TOKEN),
        );
    }

    /** @return list<Bank> */
    public static function banks(Payload $data): array
    {
        $banks = [];
        foreach ($data->rows() as $row) {
            $code = $row->text('code') ?? '';
            if ($code !== '') {
                $banks[] = new Bank($code, $row->text('name') ?? '');
            }
        }

        return $banks;
    }

    // Unlisted statuses (pending, "success-pending-validation"...) are still in flight: pending.
    private static function status(?string $status): TransactionStatus
    {
        return match (strtolower($status ?? '')) {
            'successful' => TransactionStatus::Succeeded,
            'failed' => TransactionStatus::Failed,
            'cancelled' => TransactionStatus::Abandoned,
            'reversed' => TransactionStatus::Reversed,
            default => TransactionStatus::Pending,
        };
    }

    /** Flutterwave names the event after the object; the outcome is in data.status. */
    private static function eventType(string $event, string $status): EventType
    {
        return match ([$event, $status]) {
            ['charge.completed', 'successful'] => EventType::PaymentSucceeded,
            ['charge.completed', 'failed'] => EventType::PaymentFailed,
            ['transfer.completed', 'successful'] => EventType::PayoutSucceeded,
            ['transfer.completed', 'failed'] => EventType::PayoutFailed,
            default => $event === 'refund.completed' ? EventType::RefundProcessed : EventType::Unknown,
        };
    }

    /** A fee with sub-kobo digits (Flutterwave sometimes computes them) is reported as unknown, not rounded. */
    private static function fee(string|int|float|null $value, Currency $currency): ?Money
    {
        try {
            return $value === null ? null : Money::fromMajor($value, $currency);
        } catch (VinPayException) {
            return null;
        }
    }
}
