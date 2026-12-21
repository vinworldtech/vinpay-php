<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Resources;

use VinWorld\VinPay\Data\Transaction;
use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\Internal\Validation;
use VinWorld\VinPay\Money;
use VinWorld\VinPay\PaymentProvider;
use VinWorld\VinPay\VinPayException;

final readonly class Transactions
{
    /** @internal */
    public function __construct(private PaymentProvider $adapter)
    {
    }

    /**
     * @param Money|null $expected The amount your app charged. A successful payment for any other
     *                             amount comes back as failed with an `amount_mismatch` reason.
     */
    public function verify(string $reference, ?Money $expected = null): Transaction
    {
        Validation::lookupReference($reference);
        $transaction = $this->adapter->verifyTransaction($reference);
        if ($transaction->reference !== $reference) {
            $provider = $this->adapter->name();
            throw new VinPayException(
                ErrorCode::ProviderError,
                "{$provider->value} returned transaction \"{$transaction->reference}\" when asked for \"{$reference}\"",
                $provider,
            );
        }
        if ($expected === null || !$transaction->succeeded() || $transaction->amount->equals($expected)) {
            return $transaction;
        }

        return $transaction->failedBecause(sprintf(
            'amount_mismatch: expected %s %s, received %s %s',
            $expected->toMajorString(),
            $expected->currency->value,
            $transaction->amount->toMajorString(),
            $transaction->amount->currency->value,
        ));
    }
}
