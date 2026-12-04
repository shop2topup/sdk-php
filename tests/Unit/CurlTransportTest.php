<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit;

use Shop2Topup\Client;
use Shop2Topup\Tests\Unit\Support\FakeClock;

/**
 * The real curl transport against PHP's built-in server, started on a free local port for this class only
 * and stopped in tearDownAfterClass.
 */
final class CurlTransportTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;
    private static int $port = 0;

    private static function freePort(): int
    {
        $sock = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($sock === false) {
            self::markTestSkipped('cannot open a local socket: ' . $errstr);
        }
        $name = (string) stream_socket_get_name($sock, false);
        fclose($sock);
        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    public static function setUpBeforeClass(): void
    {
        self::$port = self::freePort();
        $env = getenv();
        $env['PHP_CLI_SERVER_WORKERS'] = '4';
        $proc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, __DIR__ . '/fixtures/curl_router.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            $env
        );
        if (!is_resource($proc)) {
            self::markTestSkipped('cannot start the PHP built-in server');
        }
        self::$server = $proc;
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $c = @fsockopen('127.0.0.1', self::$port, $errno, $errstr, 0.2);
            if ($c !== false) {
                fclose($c);
                return;
            }
            usleep(50000);
        }
        self::markTestSkipped('the PHP built-in server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        self::$server = null;
    }

    /** @param array<string, mixed> $extra */
    private static function curlClient(string $prefix, array $extra = []): Client
    {
        $clock = new FakeClock();
        return new Client(self::KEY, array_merge([
            'baseUrl' => 'http://127.0.0.1:' . self::$port . $prefix,
            'sleep' => [$clock, 'sleep'],
        ], $extra));
    }

    public function testGetOverCurlCarriesTheHeaders(): void
    {
        $seen = null;
        $client = self::curlClient('/ok', ['userAgent' => 'curl-test/1', 'transport' => function ($request) use (&$seen) {
            $response = (new \Shop2Topup\Http\CurlTransport())($request);
            $seen = json_decode($response->body, true)['seen'] ?? null;
            return $response;
        }]);
        $acc = $client->account->get();
        self::assertSame('7.250000', $acc->balance);
        self::assertIsArray($seen);
        self::assertSame('GET', $seen['method']);
        self::assertSame('Bearer ' . self::KEY, $seen['authorization']);
        self::assertSame('application/json', $seen['accept']);
        self::assertStringStartsWith('shop2topup-php/1.0.0 (php/', (string) $seen['userAgent']);
        self::assertStringEndsWith(' curl-test/1', (string) $seen['userAgent']);
        self::assertNull($seen['contentType']);
    }

    public function testTheDefaultTransportIsCurl(): void
    {
        $client = self::curlClient('/ok');
        self::assertSame('7.250000', $client->account->get()->balance);
        self::assertSame('P', $client->players->check(packId: 5, playerId: '1')->playerName);
    }

    public function testPostBodyArrivesByteForByte(): void
    {
        $seen = null;
        $client = self::curlClient('/ok', ['transport' => function ($request) use (&$seen) {
            $response = (new \Shop2Topup\Http\CurlTransport())($request);
            $decoded = json_decode($response->body, true);
            $seen = $decoded['seen'] ?? null;
            return $response;
        }]);
        $client->players->check(packId: 5, playerId: 'é/1', fields: ['zone_id' => 7]);
        self::assertIsArray($seen);
        self::assertSame('POST', $seen['method']);
        self::assertSame('application/json', $seen['contentType']);
        self::assertSame('{"zone_id":"7","sub_category_id":5,"player_id":"é/1"}', base64_decode($seen['bodyBase64']));
    }

    public function testARedirectIsNeverFollowed(): void
    {
        $calls = 0;
        $client = self::curlClient('/redirect', ['transport' => function ($request) use (&$calls) {
            $calls++;
            return (new \Shop2Topup\Http\CurlTransport())($request);
        }]);
        $err = $this->catchErr(fn () => $client->account->get());
        self::assertSame('UNEXPECTED_RESPONSE', $err->code);
        self::assertSame(302, $err->status);
        self::assertSame(1, $calls);
    }

    public function testA429RetryAfterHeaderIsReadFromCurl(): void
    {
        $client = self::curlClient('/limited', ['maxRetries' => 0]);
        $err = $this->catchErr(fn () => $client->account->get());
        self::assertSame('RATE_LIMIT_EXCEEDED', $err->code);
        self::assertSame(429, $err->status);
        self::assertSame(1, $err->retryAfter);
    }

    public function testAnAttemptPastTheTimeoutIsTimeout(): void
    {
        $client = self::curlClient('/slow', ['timeout' => 0.3, 'maxRetries' => 0]);
        $t0 = microtime(true);
        $err = $this->catchErr(fn () => $client->account->get());
        self::assertSame('TIMEOUT', $err->code);
        self::assertLessThan(1.4, microtime(true) - $t0, 'curl stopped at the timeout');
    }

    public function testAClosedPortIsAConnectionErrorRetriedTwice(): void
    {
        $closed = self::freePort();
        $clock = new FakeClock();
        $client = new Client(self::KEY, ['baseUrl' => 'http://127.0.0.1:' . $closed, 'sleep' => [$clock, 'sleep'], 'clock' => [$clock, 'clock']]);
        $err = $this->catchErr(fn () => $client->account->get());
        self::assertSame('CONNECTION_ERROR', $err->code);
        self::assertSame(0, $err->status);
        self::assertCount(2, $clock->sleeps, 'two retries (maxRetries 2)');
        self::assertStringStartsWith('curl_', (string) ($err->details['cause'] ?? ''));
    }
}
