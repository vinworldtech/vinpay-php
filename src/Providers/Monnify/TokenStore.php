<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Providers\Monnify;

use Psr\SimpleCache\CacheInterface;
use Throwable;

/**
 * Keeps Monnify's access token in memory and, when a cache is given, shares it between requests.
 * The cache only saves logins: if it is down, payments carry on with a fresh token.
 *
 * @internal
 */
final class TokenStore
{
    private ?string $token = null;
    private int $expiresAt = 0;

    public function __construct(private readonly string $key, private readonly ?CacheInterface $cache)
    {
    }

    public function get(): ?string
    {
        if ($this->token === null || time() >= $this->expiresAt) {
            $this->token = null;
            try {
                $cached = $this->cache?->get($this->key);
            } catch (Throwable) {
                $cached = null;
            }
            // The expiry is stored too, so an old copy is never trusted past its time.
            if (is_array($cached) && is_string($cached['token'] ?? null) && is_int($cached['expires_at'] ?? null)
                && time() < $cached['expires_at']) {
                $this->token = $cached['token'];
                $this->expiresAt = $cached['expires_at'];
            }
        }

        return $this->token;
    }

    public function put(#[\SensitiveParameter] string $token, int $seconds): void
    {
        if ($seconds <= 0) {
            return;
        }
        $this->token = $token;
        $this->expiresAt = time() + $seconds;
        try {
            $this->cache?->set($this->key, ['token' => $token, 'expires_at' => $this->expiresAt], $seconds);
        } catch (Throwable) {
            // See the class comment.
        }
    }

    public function forget(): void
    {
        $this->token = null;
        try {
            $this->cache?->delete($this->key);
        } catch (Throwable) {
            // The next login overwrites the entry anyway.
        }
    }
}
