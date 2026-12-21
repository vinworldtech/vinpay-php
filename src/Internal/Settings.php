<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Internal;

use VinWorld\VinPay\Environment;
use VinWorld\VinPay\VinPayException;

/**
 * Typed reads from the config array. Null counts as not set, and a value of the wrong type is
 * an error that names the setting but never shows its value.
 *
 * @internal
 */
final readonly class Settings
{
    private const KNOWN = [
        'provider', 'api_key', 'secret_key', 'contract_code', 'webhook_secret', 'webhook_secret_hash',
        'allow_unsigned_test_webhooks', 'expect_environment', 'base_url', 'timeout_ms',
    ];

    /** @param array<array-key, mixed> $config */
    public function __construct(#[\SensitiveParameter] private array $config)
    {
        // A misspelt security setting must not be ignored in silence.
        $unknown = array_diff(array_keys($config), self::KNOWN);
        if ($unknown !== []) {
            throw VinPayException::invalidInput('Unknown VinPay setting: ' . implode(', ', $unknown));
        }
    }

    public function string(string $key): ?string
    {
        $value = $this->config[$key] ?? null;

        return $value === null || is_string($value) ? $value : throw self::wrongType($key, 'a string');
    }

    /** @return string|list<string>|null */
    public function strings(string $key): string|array|null
    {
        $value = $this->config[$key] ?? null;
        if (!is_array($value)) {
            return $this->string($key);
        }
        $strings = [];
        foreach ($value as $entry) {
            $strings[] = is_string($entry) ? $entry : throw self::wrongType($key, 'a string or a list of strings');
        }

        return $strings;
    }

    public function int(string $key): ?int
    {
        $value = $this->config[$key] ?? null;

        return $value === null || is_int($value) ? $value : throw self::wrongType($key, 'an integer');
    }

    public function bool(string $key): bool
    {
        $value = $this->config[$key] ?? false;

        return is_bool($value) ? $value : throw self::wrongType($key, 'true or false');
    }

    public function environment(): ?Environment
    {
        $value = $this->config['expect_environment'] ?? null;
        if ($value === null || $value instanceof Environment) {
            return $value;
        }

        return (is_string($value) ? Environment::tryFrom($value) : null)
            ?? throw self::wrongType('expect_environment', '"test" or "live"');
    }

    private static function wrongType(string $key, string $expected): VinPayException
    {
        return VinPayException::invalidInput("The VinPay setting {$key} must be {$expected}");
    }
}
