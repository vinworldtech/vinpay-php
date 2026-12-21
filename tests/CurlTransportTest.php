<?php

declare(strict_types=1);

namespace VinWorld\VinPay\Tests;

use VinWorld\VinPay\Http\CurlTransport;
use VinWorld\VinPay\Http\HttpRequest;
use VinWorld\VinPay\Http\TransportException;

/** Real curl calls, but only to a PHP server on this machine. */
final class CurlTransportTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static string $base;

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $address = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        self::$base = "http://{$address}";
        $null = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
        $process = proc_open([PHP_BINARY, '-S', $address, __DIR__ . '/Support/echo-server.php'], [1 => $null, 2 => $null], $pipes);
        self::assertNotFalse($process);
        self::$server = $process;
        for ($i = 0; $i < 100 && @fsockopen('127.0.0.1', (int) substr($address, 10), $errno, $error, 0.1) === false; $i++) {
            usleep(50_000);
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            self::$server = null;
        }
    }

    /**
     * @param array<string, string> $headers
     * @return array{method: string, uri: string, headers: array<string, string>, body: string}
     */
    private static function send(string $method, string $path, ?string $body = null, array $headers = []): array
    {
        $response = (new CurlTransport())->send(new HttpRequest($method, self::$base . $path, $headers, $body, 5_000));

        return json_decode($response->body, true, flags: JSON_THROW_ON_ERROR);
    }

    public function testSendsMethodsHeadersAndBodies(): void
    {
        $get = self::send('GET', '/a?b=c', headers: ['Authorization' => 'Bearer x']);
        self::assertSame(['GET', '/a?b=c', ''], [$get['method'], $get['uri'], $get['body']]);
        self::assertSame('Bearer x', $get['headers']['authorization']);

        $post = self::send('POST', '/p', '{"amount":100.5}', ['Content-Type' => 'application/json']);
        self::assertSame(['POST', '{"amount":100.5}'], [$post['method'], $post['body']]);
        self::assertSame('application/json', $post['headers']['content-type']);

        $empty = self::send('POST', '/login');
        self::assertSame(['POST', '', '0'], [$empty['method'], $empty['body'], $empty['headers']['content-length']]);
        self::assertArrayNotHasKey('content-type', $empty['headers']);
    }

    public function testDoesNotFollowRedirectsWithTheKey(): void
    {
        $response = (new CurlTransport())->send(new HttpRequest('GET', self::$base . '/redirect', [], null, 5_000));
        self::assertSame(302, $response->status);
        self::assertStringContainsString('"uri":"\/redirect"', $response->body);
    }

    public function testTimeoutsAndRefusedConnectionsThrow(): void
    {
        try {
            (new CurlTransport())->send(new HttpRequest('GET', self::$base . '/slow', [], null, 200));
            self::fail('expected a timeout');
        } catch (TransportException $error) {
            self::assertSame('request timed out', $error->getMessage());
        }
        $this->expectException(TransportException::class);
        (new CurlTransport())->send(new HttpRequest('GET', 'http://127.0.0.1:1/', [], null, 3_000));
    }
}
