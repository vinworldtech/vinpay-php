<?php

declare(strict_types=1);

namespace VinWorld\VinPay;

enum ProviderName: string
{
    case Paystack = 'paystack';
    case Flutterwave = 'flutterwave';
    case Monnify = 'monnify';
    /** The in-memory provider from `VinWorld\VinPay\Testing`. */
    case Fake = 'fake';
}
