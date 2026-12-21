<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Tests;

use VinWorld\VinPay\ErrorCode;
use VinWorld\VinPay\Http\HttpResponse;
use VinWorld\VinPay\VinPayException;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    protected static function fails(ErrorCode $code, callable $call, string $pattern = '//', string $label = ''): VinPayException
    {
        try {
            $call();
        } catch (VinPayException $error) {
            self::assertSame($code, $error->errorCode, trim("{$label} {$error->getMessage()}"));
            self::assertMatchesRegularExpression($pattern, $error->getMessage());

            return $error;
        }
        self::fail(trim("{$label}: expected {$code->value}, but nothing was thrown"));
    }

    protected static function fixture(string $path): string
    {
        return trim((string) file_get_contents(__DIR__ . "/fixtures/{$path}"));
    }

    protected static function json(mixed $body, int $status = 200): HttpResponse
    {
        return new HttpResponse($status, json_encode($body, JSON_THROW_ON_ERROR));
    }

    protected static function utc(?\DateTimeImmutable $date): ?string
    {
        self::assertTrue($date === null || $date->getOffset() === 0, 'dates are returned in UTC');

        return $date?->format('Y-m-d\TH:i:s.v\Z');
    }
}
