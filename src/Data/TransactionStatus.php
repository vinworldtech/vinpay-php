<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Data;

enum TransactionStatus: string
{
    case Pending = 'pending';
    case Succeeded = 'succeeded';
    case Failed = 'failed';
    case Abandoned = 'abandoned';
    case Reversed = 'reversed';
}
