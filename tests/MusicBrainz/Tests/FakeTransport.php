<?php

namespace MusicBrainz\Tests;

use WpOrg\Requests\Exception as RequestsException;
use WpOrg\Requests\Transport;

/**
 * Answers every request with a canned response, so RequestsHttpAdapter can be tested offline
 */
class FakeTransport implements Transport
{
    public static int $status = 200;

    public static string $body = '';

    public static ?RequestsException $failure = null;

    public static int $calls = 0;

    public static function reset(): void
    {
        self::$status  = 200;
        self::$body    = '';
        self::$failure = null;
        self::$calls   = 0;
    }

    /**
     * @param string $url
     * @param array<string, string> $headers
     * @param array<string, mixed>|string $data
     * @param array<string, mixed> $options
     * @throws RequestsException
     */
    public function request($url, $headers = [], $data = [], $options = []): string
    {
        self::$calls++;
        if (self::$failure !== null) {
            throw self::$failure;
        }

        return 'HTTP/1.1 ' . self::$status . " Test\r\nContent-Type: text/plain\r\n\r\n" . self::$body;
    }

    /**
     * @param array<array-key, mixed> $requests
     * @param array<string, mixed> $options
     * @return array<array-key, mixed>
     */
    public function request_multiple($requests, $options): array
    {
        return [];
    }

    /**
     * @param array<string, bool> $capabilities
     */
    public static function test($capabilities = []): bool
    {
        return true;
    }
}
