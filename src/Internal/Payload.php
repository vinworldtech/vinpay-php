<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Internal;

/**
 * Typed reads from a decoded provider body, where any field may be missing or of another type.
 *
 * @internal
 */
final readonly class Payload
{
    /** @param array<array-key, mixed> $data */
    public function __construct(public array $data)
    {
    }

    public function value(string $key): mixed
    {
        return $this->data[$key] ?? null;
    }

    public function text(string $key): ?string
    {
        $value = $this->value($key);

        return is_string($value) ? $value : null;
    }

    /** An id or reference that a provider may send as a string or a number. */
    public function id(string $key): ?string
    {
        $value = $this->value($key);

        return is_string($value) || is_int($value) ? (string) $value : null;
    }

    public function amount(string $key): string|int|float|null
    {
        $value = $this->value($key);

        return (is_string($value) && $value !== '') || is_int($value) || is_float($value) ? $value : null;
    }

    /** The nested object, or an empty one. */
    public function child(string $key): self
    {
        $value = $this->value($key);

        return new self(is_array($value) ? $value : []);
    }

    /** @return list<self> */
    public function rows(): array
    {
        $rows = [];
        foreach ($this->data as $row) {
            if (is_array($row)) {
                $rows[] = new self($row);
            }
        }

        return $rows;
    }

    /**
     * Metadata as sent at checkout. Only flat string, number and boolean values survive.
     *
     * @return array<array-key, string|int|float|bool>
     */
    public function metadata(string $key): array
    {
        $value = $this->value($key);
        if (!is_array($value) || array_is_list($value)) {
            return [];
        }

        return array_filter(
            $value,
            static fn (mixed $entry): bool => is_string($entry) || is_int($entry) || is_float($entry) || is_bool($entry),
        );
    }

    /**
     * A copy with every `$secretKey` value hidden: with your keys, a card token can charge the
     * card again, and raw bodies tend to end up in logs.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public static function redact(array $data, string $secretKey): array
    {
        foreach ($data as $key => $entry) {
            if ($key === $secretKey && $entry !== null) {
                $data[$key] = '[redacted]';
            } elseif (is_array($entry)) {
                $data[$key] = self::redact($entry, $secretKey);
            }
        }

        return $data;
    }
}
