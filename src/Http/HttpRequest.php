<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Http;

final readonly class HttpRequest
{
    /**
     * @param non-empty-string $method
     * @param non-empty-string $url
     * @param array<string, string> $headers Includes the Authorization header: do not log them.
     */
    public function __construct(
        public string $method,
        public string $url,
        #[\SensitiveParameter] public array $headers,
        public ?string $body,
        public int $timeoutMs,
    ) {
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return ['method' => $this->method, 'url' => $this->url, 'timeoutMs' => $this->timeoutMs];
    }
}
