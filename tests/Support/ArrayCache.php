<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Tests\Support;

use DateInterval;
use Psr\SimpleCache\CacheInterface;
use RuntimeException;

/** A PSR-16 cache in memory. With `$broken`, every call throws, like a Redis server that is down. */
final class ArrayCache implements CacheInterface
{
    /** @var array<string, mixed> */
    public array $items = [];
    /** @var array<string, int|DateInterval|null> */
    public array $ttls = [];

    public function __construct(private readonly bool $broken = false)
    {
    }

    private function check(): void
    {
        if ($this->broken) {
            throw new RuntimeException('cache is down');
        }
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $this->check();

        return $this->items[$key] ?? $default;
    }

    public function set(string $key, mixed $value, null|int|DateInterval $ttl = null): bool
    {
        $this->check();
        $this->items[$key] = $value;
        $this->ttls[$key] = $ttl;

        return true;
    }

    public function delete(string $key): bool
    {
        $this->check();
        unset($this->items[$key]);

        return true;
    }

    public function clear(): bool
    {
        $this->items = [];

        return true;
    }

    public function getMultiple(iterable $keys, mixed $default = null): iterable
    {
        throw new RuntimeException('not used');
    }

    public function setMultiple(iterable $values, null|int|DateInterval $ttl = null): bool
    {
        throw new RuntimeException('not used');
    }

    public function deleteMultiple(iterable $keys): bool
    {
        throw new RuntimeException('not used');
    }

    public function has(string $key): bool
    {
        return isset($this->items[$key]);
    }
}
