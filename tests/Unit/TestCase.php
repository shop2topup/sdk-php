<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit;

use Shop2Topup\Client;
use Shop2Topup\Http\HttpResponse;
use Shop2Topup\Shop2TopupException;
use Shop2Topup\Tests\Unit\Support\FakeClock;
use Shop2Topup\Tests\Unit\Support\FakeTransport;

abstract class TestCase extends \PHPUnit\Framework\TestCase
{
    public const BASE = 'https://api.test/endpoints/v1';
    public const KEY_ID = 'kid_test01';
    public const KEY_SECRET = 'S3cretPart_9f8e7d6c5b4a3210';
    public const KEY = self::KEY_ID . '.' . self::KEY_SECRET;
    public const ORDER_ID = '0b6f3c2e-6a51-4d7e-9a43-1f2d3c4b5a69';
    public const UUID_V4 = '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D';

    /** Path of a spec file: spec/ sits next to the package in the public sdk-php repo, one level up in the source repo. */
    protected static function specPath(string $name): string
    {
        $local = dirname(__DIR__, 2) . '/spec/' . $name;
        return is_file($local) ? $local : dirname(__DIR__, 3) . '/spec/' . $name;
    }

    /** @param array<string, string> $headers */
    protected static function json(int $status, mixed $body, array $headers = []): HttpResponse
    {
        return new HttpResponse($status, ['content-type' => 'application/json'] + $headers, (string) json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** A JSON response from literal JSON text (to control how numbers are written). */
    protected static function rawJson(int $status, string $text): HttpResponse
    {
        return new HttpResponse($status, ['content-type' => 'application/json'], $text);
    }

    /** @param array<string, string> $headers */
    protected static function text(int $status, string $body, array $headers = []): HttpResponse
    {
        return new HttpResponse($status, $headers, $body);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array<string, mixed>
     */
    protected static function errBody(string $code, array $extra = []): array
    {
        return [
            'success' => false,
            'error' => array_merge(['code' => $code, 'message' => $code . ' message', 'action' => 'FIX_INPUT', 'retryable' => false, 'retry_after' => null], $extra),
        ];
    }

    /**
     * @param array<string, mixed> $over
     * @return array<string, mixed>
     */
    protected static function orderRaw(array $over = []): array
    {
        return array_merge([
            'order_id' => self::ORDER_ID,
            'status' => 'pending',
            'player_id' => '123456789',
            'player_name' => 'ProGamer99',
            'subcategory_name' => 'FF 100 Diamonds',
            'quantity' => 1,
            'charged_amount' => '0.950000',
            'currency' => 'USD',
            'created_at' => '2026-12-02T10:00:00Z',
            'completed_at' => null,
        ], $over);
    }

    /**
     * @param array<string, mixed> $extra
     * @return array{0: Client, 1: FakeClock}
     */
    protected static function makeClient(FakeTransport $transport, ?FakeClock $clock = null, array $extra = []): array
    {
        $clock ??= new FakeClock();
        $client = new Client(self::KEY, array_merge([
            'baseUrl' => self::BASE,
            'transport' => $transport,
            'clock' => [$clock, 'clock'],
            'sleep' => [$clock, 'sleep'],
            'catalogCache' => 0, // CatalogCacheTest turns it on, with its own folder
        ], $extra));
        return [$client, $clock];
    }

    /** Runs $fn and returns the Shop2TopupException it throws (fails when it throws nothing or something else). */
    protected function catchErr(callable $fn): Shop2TopupException
    {
        try {
            $fn();
        } catch (Shop2TopupException $e) {
            return $e;
        }
        self::fail('expected a Shop2TopupException, none thrown');
    }

    protected static function assertBetween(float $lo, float $hi, float $v): void
    {
        self::assertGreaterThanOrEqual($lo, $v);
        self::assertLessThanOrEqual($hi, $v);
    }
}
