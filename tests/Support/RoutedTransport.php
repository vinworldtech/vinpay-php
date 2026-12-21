<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Tests\Support;

use Closure;
use VinWorld\VinPay\Http\HttpRequest;
use VinWorld\VinPay\Http\HttpResponse;
use VinWorld\VinPay\Http\HttpTransport;

/** Routes requests by "METHOD path" to canned responses and records every call. */
final class RoutedTransport implements HttpTransport
{
    /** @var list<HttpRequest> */
    public array $calls = [];

    /** @param array<string, HttpResponse|Closure(HttpRequest): HttpResponse> $routes */
    public function __construct(private readonly array $routes = [])
    {
    }

    public function send(HttpRequest $request): HttpResponse
    {
        $this->calls[] = $request;
        $route = $this->routes["{$request->method} " . self::path($request)]
            ?? new HttpResponse(404, '{"status":false,"message":"no route"}');

        return $route instanceof Closure ? $route($request) : $route;
    }

    public static function path(HttpRequest $request): string
    {
        return (string) parse_url($request->url, PHP_URL_PATH);
    }

    /** @return array<array-key, mixed> */
    public static function query(HttpRequest $request): array
    {
        parse_str((string) parse_url($request->url, PHP_URL_QUERY), $query);

        return $query;
    }

    /** @return list<HttpRequest> */
    public function callsTo(string $path): array
    {
        return array_values(array_filter($this->calls, static fn (HttpRequest $call): bool => self::path($call) === $path));
    }
}
