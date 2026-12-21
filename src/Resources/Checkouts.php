<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Resources;

use VinWorld\VinPay\Data\Checkout;
use VinWorld\VinPay\Data\CheckoutInput;
use VinWorld\VinPay\Internal\Validation;
use VinWorld\VinPay\PaymentProvider;

final readonly class Checkouts
{
    /** @internal */
    public function __construct(private PaymentProvider $adapter)
    {
    }

    /** Never retried automatically: to retry, repeat the call with the same reference. */
    public function create(CheckoutInput $input): Checkout
    {
        Validation::checkout($input);

        return $this->adapter->createCheckout($input);
    }
}
