<?php

declare(strict_types=1);

namespace VinWorld\VinPay;

enum ErrorCode: string
{
    case InvalidInput = 'invalid_input';
    case AuthFailed = 'auth_failed';
    case NotFound = 'not_found';
    case DuplicateReference = 'duplicate_reference';
    case InvalidSignature = 'invalid_signature';
    case ProviderUnavailable = 'provider_unavailable';
    case RateLimited = 'rate_limited';
    case ProviderError = 'provider_error';

    public function retryable(): bool
    {
        return $this === self::ProviderUnavailable || $this === self::RateLimited;
    }
}
