<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Http;

use Closure;
use JsonException;
use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\Internal\Json;
use VinWorld\VinPay\Internal\Payload;
use VinWorld\VinPay\Internal\Validation;
use VinWorld\VinPay\ProviderName;
use VinWorld\VinPay\VinPayException;

/** @internal */
final readonly class HttpClient
{
    public const DEFAULT_TIMEOUT_MS = 12_000;

    private HttpTransport $transport;
    private int $timeoutMs;

    /**
     * @param Closure(): array<string, string> $authHeaders Called before every request, so adapters
     *                                                      can refresh short-lived tokens (Monnify).
     * @param int $readRetries How many times a failed GET is repeated when the error is retryable.
     */
    public function __construct(
        private ProviderName $provider,
        private string $baseUrl,
        private Closure $authHeaders,
        ?HttpTransport $transport = null,
        ?int $timeoutMs = null,
        private int $readRetries = 2,
        private int $retryDelayMs = 250,
    ) {
        if ($timeoutMs !== null && $timeoutMs <= 0) {
            throw VinPayException::invalidInput('The timeout must be a positive number of milliseconds');
        }
        Validation::baseUrl($baseUrl);
        $this->transport = $transport ?? new CurlTransport();
        $this->timeoutMs = $timeoutMs ?? self::DEFAULT_TIMEOUT_MS;
    }

    /** @param array<string, string|int|null> $query */
    public function get(string $path, array $query = []): Payload
    {
        for ($attempt = 0; ; $attempt++) {
            try {
                return $this->send('GET', $path, null, $query);
            } catch (VinPayException $error) {
                if (!$error->retryable || $attempt >= $this->readRetries) {
                    throw $error;
                }
                usleep(($this->retryDelayMs * 1000) << $attempt);
            }
        }
    }

    /**
     * Never retried here: a POST that timed out may still have succeeded at the provider.
     * Only the caller can retry safely, by repeating the same reference.
     *
     * @param array<string, mixed>|null $body
     */
    public function post(string $path, ?array $body = null): Payload
    {
        return $this->send('POST', $path, $body === null ? null : Json::encode($body));
    }

    /**
     * @param array<string, string|int|null> $query
     * @return non-empty-string
     */
    public static function buildUrl(string $baseUrl, string $path, array $query = []): string
    {
        $url = rtrim($baseUrl, '/') . '/' . ltrim($path, '/');
        $query = http_build_query($query, '', '&', PHP_QUERY_RFC3986);

        return $query === '' ? $url : "{$url}?{$query}";
    }

    /**
     * @param non-empty-string $method
     * @param array<string, string|int|null> $query
     */
    private function send(string $method, string $path, ?string $body, array $query = []): Payload
    {
        $headers = ['Accept' => 'application/json', ...($this->authHeaders)()];
        if ($body !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        $url = self::buildUrl($this->baseUrl, $path, $query);
        try {
            $response = $this->transport->send(new HttpRequest($method, $url, $headers, $body, $this->timeoutMs));
        } catch (TransportException $cause) {
            throw new VinPayException(
                ErrorCode::ProviderUnavailable,
                "{$this->provider->value} did not respond: {$cause->getMessage()}",
                $this->provider,
                previous: $cause,
            );
        }

        $ok = $response->status >= 200 && $response->status < 300;
        $payload = null;
        try {
            $payload = trim($response->body) === '' ? null : Json::decode($response->body);
        } catch (JsonException $cause) {
            // An error page (HTML from a proxy, say) still deserves the status-based error below.
            if ($ok) {
                throw $this->unusable('a response that is not JSON', $response->status, $cause);
            }
        }
        if (!$ok) {
            $message = self::providerMessage($payload) ?? "HTTP {$response->status}";
            throw new VinPayException(
                self::codeForStatus($response->status),
                "{$this->provider->value}: {$message}",
                $this->provider,
                $response->status,
            );
        }
        if (!is_array($payload)) {
            throw $this->unusable($payload === null ? 'an empty response' : 'an unexpected response', $response->status);
        }

        return new Payload($payload);
    }

    private function unusable(string $what, int $status, ?JsonException $cause = null): VinPayException
    {
        return new VinPayException(
            ErrorCode::ProviderError,
            "{$this->provider->value} returned {$what}",
            $this->provider,
            $status,
            $cause,
        );
    }

    private static function codeForStatus(int $status): ErrorCode
    {
        return match (true) {
            $status === 401, $status === 403 => ErrorCode::AuthFailed,
            $status === 404 => ErrorCode::NotFound,
            $status === 408, $status >= 500 => ErrorCode::ProviderUnavailable,
            $status === 429 => ErrorCode::RateLimited,
            default => ErrorCode::ProviderError,
        };
    }

    /** Paystack and Flutterwave use `message`; Monnify uses `responseMessage`. */
    private static function providerMessage(mixed $payload): ?string
    {
        foreach (['message', 'responseMessage'] as $key) {
            $value = is_array($payload) ? ($payload[$key] ?? null) : null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }
}
