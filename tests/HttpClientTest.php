<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Tests;

use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\Http\HttpClient;
use VinWorld\VinPay\Http\HttpRequest;
use VinWorld\VinPay\Http\HttpResponse;
use VinWorld\VinPay\Http\HttpTransport;
use VinWorld\VinPay\Http\TransportException;
use VinWorld\VinPay\ProviderName;

final class HttpClientTest extends TestCase
{
    /** @param list<HttpResponse|TransportException> $responses */
    private static function transport(array $responses): HttpTransport
    {
        return new class ($responses) implements HttpTransport {
            /** @var list<HttpRequest> */
            public array $calls = [];

            /** @param list<HttpResponse|TransportException> $responses */
            public function __construct(private array $responses)
            {
            }

            public function send(HttpRequest $request): HttpResponse
            {
                $this->calls[] = $request;
                $next = array_shift($this->responses);

                return $next instanceof HttpResponse ? $next : throw $next ?? new TransportException('out of responses');
            }
        };
    }

    private static function client(HttpTransport $transport, int $retries = 2): HttpClient
    {
        return new HttpClient(
            ProviderName::Paystack,
            'https://api.example.test',
            static fn (): array => ['Authorization' => 'Bearer sk_test_x'],
            $transport,
            readRetries: $retries,
            retryDelayMs: 1,
        );
    }

    public function testGetSendsAuthHeadersAndQueryAndParsesJson(): void
    {
        $transport = self::transport([new HttpResponse(200, '{"status":true}')]);
        $result = self::client($transport)->get('/bank', ['country' => 'nigeria', 'page' => 2, 'skip' => null]);
        self::assertSame(['status' => true], $result->data);
        $call = $transport->calls[0];
        self::assertSame('https://api.example.test/bank?country=nigeria&page=2', $call->url);
        self::assertSame('Bearer sk_test_x', $call->headers['Authorization']);
        self::assertSame(['GET', null, 12_000], [$call->method, $call->body, $call->timeoutMs]);
    }

    public function testGetRetriesARetryableFailureThenSucceeds(): void
    {
        $transport = self::transport([new HttpResponse(503, ''), new HttpResponse(429, ''), new HttpResponse(200, '{"ok":1}')]);
        self::assertSame(['ok' => 1], self::client($transport)->get('/x')->data);
        self::assertCount(3, $transport->calls);
    }

    public function testGetGivesUpAfterTheRetryBudget(): void
    {
        $transport = self::transport(array_fill(0, 5, new HttpResponse(502, '')));
        $error = self::fails(ErrorCode::ProviderUnavailable, static fn () => self::client($transport)->get('/x'));
        self::assertTrue($error->retryable);
        self::assertCount(3, $transport->calls);
    }

    public function testPostIsNeverRetriedEvenOnARetryableError(): void
    {
        $transport = self::transport([new HttpResponse(503, ''), new HttpResponse(200, '{}')]);
        self::fails(ErrorCode::ProviderUnavailable, static fn () => self::client($transport)->post('/charge', ['a' => 1]));
        self::assertCount(1, $transport->calls);
        self::assertSame('{"a":1}', $transport->calls[0]->body);
        self::assertSame('application/json', $transport->calls[0]->headers['Content-Type']);
    }

    public function testStatusCodesMapToErrorCodesWithTheProviderMessage(): void
    {
        $cases = [401 => ErrorCode::AuthFailed, 403 => ErrorCode::AuthFailed, 404 => ErrorCode::NotFound,
            400 => ErrorCode::ProviderError, 302 => ErrorCode::ProviderError, 408 => ErrorCode::ProviderUnavailable,
            429 => ErrorCode::RateLimited, 500 => ErrorCode::ProviderUnavailable];
        foreach ($cases as $status => $code) {
            $transport = self::transport([new HttpResponse($status, '{"message":"Nope"}')]);
            $error = self::fails($code, static fn () => self::client($transport, 0)->get('/x'), '/Nope/');
            self::assertSame($status, $error->status);
            self::assertSame(ProviderName::Paystack, $error->provider);
        }
        $transport = self::transport([new HttpResponse(400, '{"responseMessage":"Bad contract"}')]);
        self::fails(ErrorCode::ProviderError, static fn () => self::client($transport)->post('/x', []), '/Bad contract/');
    }

    public function testNetworkFailuresBecomeProviderUnavailable(): void
    {
        $transport = self::transport([new TransportException('request timed out')]);
        self::fails(ErrorCode::ProviderUnavailable, static fn () => self::client($transport, 0)->get('/x'), '/timed out/');
    }

    public function testUnusableSuccessBodiesAreProviderErrors(): void
    {
        foreach (['<html>', '', '5', 'null'] as $body) {
            $transport = self::transport([new HttpResponse(200, $body)]);
            self::fails(ErrorCode::ProviderError, static fn () => self::client($transport)->get('/x'), label: $body);
        }
        $transport = self::transport([new HttpResponse(404, '<html>Not found</html>')]);
        self::fails(ErrorCode::NotFound, static fn () => self::client($transport)->get('/x'));
    }

    public function testBuildUrlJoinsPathsAndEncodesQueries(): void
    {
        self::assertSame('https://a.test/v3/payments', HttpClient::buildUrl('https://a.test/v3', '/payments'));
        self::assertSame('https://a.test/v3/payments', HttpClient::buildUrl('https://a.test/v3/', 'payments'));
        self::assertSame('https://a.test/q?ref=MNFY%7C1', HttpClient::buildUrl('https://a.test', 'q', ['ref' => 'MNFY|1']));
    }

    public function testAKeyIsOnlySentOverHttpsOrToLocalhost(): void
    {
        $create = static fn (string $url): HttpClient => new HttpClient(
            ProviderName::Paystack,
            $url,
            static fn (): array => [],
            self::transport([]),
        );
        foreach (['http://proxy.example.com', 'http://localhost.evil.test', 'not a url'] as $url) {
            self::fails(ErrorCode::InvalidInput, static fn () => $create($url));
        }
        foreach (['https://proxy.example.com', 'http://localhost:8080', 'http://127.0.0.1:1'] as $url) {
            self::assertInstanceOf(HttpClient::class, $create($url));
        }
    }

    public function testTheTimeoutMustBePositive(): void
    {
        self::fails(ErrorCode::InvalidInput, static fn () => new HttpClient(
            ProviderName::Paystack,
            'https://a.test',
            static fn (): array => [],
            timeoutMs: 0,
        ));
    }
}
