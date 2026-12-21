<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Providers\Monnify;

use DateTimeImmutable;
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
    // Together with your keys it can charge the card again.
    private const CARD_TOKEN = 'cardToken';
    // Monnify writes times in Lagos local time with no offset. Nigeria keeps UTC+1 all year.
    private const LAGOS_OFFSET = '+01:00';

    public static function transaction(Payload $data, Payload $response): Transaction
    {
        $code = strtoupper($data->text('currencyCode') ?? $data->text('currency') ?? 'NGN');
        $currency = Currency::tryFrom($code) ?? throw new VinPayException(
            ErrorCode::ProviderError,
            "Monnify returned an unsupported currency: {$code}",
            ProviderName::Monnify,
        );
        $rawStatus = strtoupper($data->text('paymentStatus') ?? '');
        $status = self::status($rawStatus);
        // Before payment Monnify reports amountPaid 0; the amount due is then the useful figure.
        $paid = self::amount($data, 'amountPaid', $currency);
        $amount = $paid !== null && $paid->minor > 0
            ? $paid
            : (self::amount($data, 'totalPayable', $currency) ?? $paid ?? new Money(0, $currency));
        $settled = self::amount($data, 'settlementAmount', $currency);
        $customer = $data->child('customer');
        $method = $data->text('paymentMethod');

        return new Transaction(
            reference: $data->id('paymentReference') ?? '',
            providerReference: $data->id('transactionReference'),
            provider: ProviderName::Monnify,
            status: $status,
            amount: $amount,
            // Monnify reports what it settles, not the fee; the difference is the fee.
            fees: $settled !== null && $settled->minor <= $amount->minor && $amount->minor > 0
                ? new Money($amount->minor - $settled->minor, $currency)
                : null,
            channel: $method === null ? null : strtolower($method),
            paidAt: $status === TransactionStatus::Succeeded ? self::date($data->text('paidOn')) : null,
            customer: new Payer($customer->text('email'), $customer->text('name')),
            metadata: $data->metadata('metaData'),
            failureReason: $status === TransactionStatus::Failed ? strtolower($rawStatus) : null,
            raw: Payload::redact($response->data, self::CARD_TOKEN),
        );
    }

    public static function event(Payload $body, string $bodyDigest): WebhookEvent
    {
        $event = $body->text('eventType') ?? '';
        if ($event === '') {
            throw new VinPayException(
                ErrorCode::ProviderError,
                'Monnify webhook has no eventType',
                ProviderName::Monnify,
            );
        }
        $data = $body->child('eventData');
        // Collections carry your reference as paymentReference; payouts and refunds as reference.
        $reference = $data->text('paymentReference') ?? $data->text('refundReference') ?? $data->text('reference') ?? '';
        // The transaction reference is Monnify's own id for the payment, and stays the same on resends.
        $objectId = $data->text('transactionReference') ?? $reference;

        return new WebhookEvent(
            id: $event . ':' . ($objectId === '' ? $bodyDigest : $objectId),
            type: self::eventType($event),
            reference: $reference === '' ? null : $reference,
            provider: ProviderName::Monnify,
            occurredAt: self::date($data->text('paidOn') ?? $data->text('completedOn') ?? $data->text('createdOn')),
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

    /** Reads both Monnify styles, "25/07/2022 11:20:20 AM" and "2021-11-17 11:28:42.615", as Lagos time. */
    public static function date(?string $value): ?DateTimeImmutable
    {
        $text = trim($value ?? '');
        if (preg_match('~^(\d{2})/(\d{2})/(\d{4}) (\d{1,2}):(\d{2}):(\d{2}) ?(AM|PM)$~Di', $text, $part) === 1) {
            $hour = (int) $part[4] % 12 + (strtoupper($part[7]) === 'PM' ? 12 : 0);
            $text = sprintf('%s-%s-%sT%02d:%s:%s', $part[3], $part[2], $part[1], $hour, $part[5], $part[6]);
        }

        // Only used when the text carries no offset of its own.
        return Dates::iso($text, self::LAGOS_OFFSET);
    }

    // PENDING and anything unlisted stay pending, never succeeded.
    // OVERPAID counts as paid: `amount` holds what was actually paid, so `verify` with an expected
    // amount still flags the difference. PARTIALLY_PAID is a failure: the order is not covered.
    private static function status(string $status): TransactionStatus
    {
        return match ($status) {
            'PAID', 'OVERPAID' => TransactionStatus::Succeeded,
            'PARTIALLY_PAID', 'FAILED' => TransactionStatus::Failed,
            'REVERSED' => TransactionStatus::Reversed,
            'CANCELLED', 'USER_CANCELLED', 'EXPIRED' => TransactionStatus::Abandoned,
            default => TransactionStatus::Pending,
        };
    }

    private static function eventType(string $event): EventType
    {
        return match ($event) {
            'SUCCESSFUL_TRANSACTION' => EventType::PaymentSucceeded,
            'REJECTED_PAYMENT' => EventType::PaymentFailed,
            'SUCCESSFUL_DISBURSEMENT' => EventType::PayoutSucceeded,
            'FAILED_DISBURSEMENT', 'REVERSED_DISBURSEMENT' => EventType::PayoutFailed,
            'SUCCESSFUL_REFUND' => EventType::RefundProcessed,
            default => EventType::Unknown,
        };
    }

    private static function amount(Payload $data, string $key, Currency $currency): ?Money
    {
        $value = $data->amount($key);

        return $value === null ? null : Money::fromMajor($value, $currency);
    }
}
