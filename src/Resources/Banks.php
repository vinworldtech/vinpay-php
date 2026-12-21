<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Resources;

use VinWorld\VinPay\Data\Bank;
use VinWorld\VinPay\Data\ResolvedAccount;
use VinWorld\VinPay\Internal\Validation;
use VinWorld\VinPay\PaymentProvider;

final readonly class Banks
{
    /** @internal */
    public function __construct(private PaymentProvider $adapter)
    {
    }

    /** @return list<Bank> */
    public function list(): array
    {
        return $this->adapter->listBanks();
    }

    public function resolveAccount(string $accountNumber, string $bankCode): ResolvedAccount
    {
        Validation::accountLookup($accountNumber, $bankCode);

        return $this->adapter->resolveAccount($accountNumber, $bankCode);
    }
}
