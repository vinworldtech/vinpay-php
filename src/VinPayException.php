<?php

declare(strict_types=1);

namespace VinWorld\VinPay;

use RuntimeException;
use Throwable;

/** Every VinPay failure. PHP reserves `$code` for an integer, so the stable code is `$errorCode`. */
final class VinPayException extends RuntimeException
{
    /** True when the same call may succeed if repeated later. */
    public readonly bool $retryable;

    /** @param int|null $status HTTP status from the provider, when the error came from a response. */
    public function __construct(
        public readonly ErrorCode $errorCode,
        string $message,
        public readonly ?ProviderName $provider = null,
        public readonly ?int $status = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
        $this->retryable = $errorCode->retryable();
    }

    public static function invalidInput(string $message): self
    {
        return new self(ErrorCode::InvalidInput, $message);
    }
}
