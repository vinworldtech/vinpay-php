<?php

declare(strict_types=1);

namespace VinWorld\VinPay;

// Every supported currency has two minor-unit digits. One with a different exponent needs a
// per-currency table in Money before it is added here.
enum Currency: string
{
    case NGN = 'NGN';
}
