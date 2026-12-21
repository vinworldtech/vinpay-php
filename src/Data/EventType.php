<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Data;

enum EventType: string
{
    case PaymentSucceeded = 'payment.succeeded';
    case PaymentFailed = 'payment.failed';
    case PayoutSucceeded = 'payout.succeeded';
    case PayoutFailed = 'payout.failed';
    case RefundProcessed = 'refund.processed';
    case Unknown = 'unknown';
}
