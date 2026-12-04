<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit;

use Shop2Topup\Http\TransportException;
use Shop2Topup\Tests\Unit\Support\FakeTransport;

final class RetriesTest extends TestCase
{
    private const ACCOUNT = ['success' => true, 'account' => ['email' => 'a@b.c', 'wallet' => '5.000000']];

    private static function down(): TransportException
    {
        return new TransportException('Failed to connect to api.test port 443: Connection refused', false, 'curl_7');
    }

    public function test5xxThenSuccessOneRetryAfterHalfASecondPlusJitter(): void
    {
        $t = new FakeTransport(self::text(502, '<html>Bad Gateway</html>'), self::json(200, self::ACCOUNT));
        [$client, $clock] = self::makeClient($t);
        self::assertSame('5.000000', $client->account->get()->balance);
        self::assertCount(2, $t->calls);
        self::assertCount(1, $clock->sleeps);
        self::assertBetween(0.5, 0.75, $clock->sleeps[0]);
    }

    public function testInternalErrorWithRetryAfterWaitsTheServerValue(): void
    {
        $t = new FakeTransport(
            self::json(500, self::errBody('INTERNAL_ERROR', ['action' => 'RETRY_LATER', 'retryable' => true, 'retry_after' => 30]), ['retry-after' => '30']),
            self::json(200, self::ACCOUNT)
        );
        [$client, $clock] = self::makeClient($t);
        $client->account->get();
        self::assertCount(2, $t->calls);
        self::assertBetween(30.0, 30.25, $clock->sleeps[0]);
    }

    public function testTransportErrorThenSuccessBackoffDoubles(): void
    {
        $t = new FakeTransport(self::down(), self::down(), self::json(200, self::ACCOUNT));
        [$client, $clock] = self::makeClient($t);
        $client->account->get();
        self::assertCount(3, $t->calls);
        self::assertBetween(0.5, 0.75, $clock->sleeps[0]);
        self::assertBetween(1.0, 1.25, $clock->sleeps[1]);
    }

    public function testRetriesStopAfterMaxRetries(): void
    {
        $t1 = new FakeTransport(self::text(503, 'down'), self::text(503, 'down'), self::text(503, 'down'));
        [$c1] = self::makeClient($t1);
        $e1 = $this->catchErr(fn () => $c1->account->get());
        self::assertSame('UNEXPECTED_RESPONSE', $e1->code);
        self::assertSame(503, $e1->status);
        self::assertCount(3, $t1->calls);

        $t2 = new FakeTransport(self::text(503, 'down'));
        [$c2, $clock] = self::makeClient($t2, null, ['maxRetries' => 0]);
        $this->catchErr(fn () => $c2->account->get());
        self::assertCount(1, $t2->calls);
        self::assertSame([], $clock->sleeps);
    }

    public function test429WithRetryAfter2WaitsThenSucceeds(): void
    {
        $t = new FakeTransport(
            self::json(429, self::errBody('RATE_LIMIT_EXCEEDED', ['action' => 'RETRY_LATER', 'retryable' => true, 'retry_after' => 2, 'details' => ['limit' => 60, 'remaining' => 0, 'retry_after' => 2, 'window_seconds' => 60]]), ['retry-after' => '2']),
            self::json(200, self::ACCOUNT)
        );
        [$client, $clock] = self::makeClient($t);
        $client->account->get();
        self::assertCount(2, $t->calls);
        self::assertBetween(2.0, 2.25, $clock->sleeps[0]);
    }

    public function test429WithOnlyARetryAfterHeaderIsRetriedAfterTheHeaderValue(): void
    {
        $t = new FakeTransport(self::text(429, 'Too Many Requests', ['Retry-After' => '3']), self::json(200, self::ACCOUNT));
        [$client, $clock] = self::makeClient($t);
        $client->account->get();
        self::assertBetween(3.0, 3.25, $clock->sleeps[0]);
    }

    public function test429With5400IsThrownAtOnceNoWait(): void
    {
        $t = new FakeTransport(self::json(429, self::errBody('RATE_LIMIT_EXCEEDED', ['action' => 'RETRY_LATER', 'retryable' => true, 'retry_after' => 5400]), ['retry-after' => '5400']));
        [$client, $clock] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->account->get());
        self::assertSame('RATE_LIMIT_EXCEEDED', $err->code);
        self::assertSame(5400, $err->retryAfter);
        self::assertCount(1, $t->calls);
        self::assertSame([], $clock->sleeps);
    }

    public function testRaisedMaxRetryWaitSleepsThroughA45sRetryAfter(): void
    {
        $t = new FakeTransport(self::json(429, self::errBody('RATE_LIMIT_EXCEEDED', ['retryable' => true, 'retry_after' => 45])), self::json(200, self::ACCOUNT));
        [$client, $clock] = self::makeClient($t, null, ['maxRetryWait' => 60]);
        $client->account->get();
        self::assertBetween(45.0, 45.25, $clock->sleeps[0]);
    }

    public function testPlayerBusyIsRetriedPlayerCheckUnavailableWith60sIsNot(): void
    {
        $t = new FakeTransport(
            self::json(429, self::errBody('PLAYER_BUSY', ['action' => 'RETRY_SOON', 'retryable' => true, 'retry_after' => 5])),
            self::json(200, ['success' => true, 'data' => ['player_id' => '1', 'player_name' => 'P']]),
            self::json(503, self::errBody('PLAYER_CHECK_UNAVAILABLE', ['action' => 'RETRY_LATER', 'retryable' => true, 'retry_after' => 60]), ['retry-after' => '60'])
        );
        [$client, $clock] = self::makeClient($t);
        self::assertSame('P', $client->players->check(packId: 1, playerId: '1')->playerName);
        self::assertBetween(5.0, 5.25, $clock->sleeps[0]);
        $err = $this->catchErr(fn () => $client->players->check(packId: 1, playerId: '1'));
        self::assertSame('PLAYER_CHECK_UNAVAILABLE', $err->code);
        self::assertTrue($err->retryable);
        self::assertSame(60, $err->retryAfter);
        self::assertCount(3, $t->calls, 'the unavailable check was sent once (≤ maxRetries + 1)');
    }

    public function testNeverRetried400AndRetryableWithoutRetryAfter(): void
    {
        $t = new FakeTransport(
            self::json(400, self::errBody('INVALID_SUBCATEGORY')),
            self::json(400, self::errBody('OUT_OF_STOCK', ['action' => 'RETRY_LATER', 'retryable' => true])),
            self::json(409, self::errBody('PRODUCT_UNAVAILABLE', ['action' => 'RETRY_LATER', 'retryable' => true]))
        );
        [$client, $clock] = self::makeClient($t);
        foreach (['INVALID_SUBCATEGORY', 'OUT_OF_STOCK', 'PRODUCT_UNAVAILABLE'] as $code) {
            self::assertSame($code, $this->catchErr(fn () => $client->catalog->price(1))->code);
        }
        self::assertCount(3, $t->calls);
        self::assertSame([], $clock->sleeps);
    }

    public function testPerAttemptTimeoutIsRetriedAllAttemptsTimingOutThrowsTimeout(): void
    {
        $t = new FakeTransport('hang', self::json(200, self::ACCOUNT), 'hang', 'hang', 'hang');
        [$client] = self::makeClient($t, null, ['timeout' => 0.03]);
        self::assertSame('a@b.c', $client->account->get()->email);
        self::assertCount(2, $t->calls);
        self::assertSame(0.03, $t->calls[0]->timeout, 'the timeout reaches the transport');
        $err = $this->catchErr(fn () => $client->account->get());
        self::assertSame('TIMEOUT', $err->code);
        self::assertSame('RETRY_SOON', $err->action);
        self::assertTrue($err->retryable);
        self::assertSame(0, $err->status);
        self::assertCount(5, $t->calls);
    }

    public function testRetryAfterAsAnHttpDate(): void
    {
        $t = new FakeTransport(self::text(503, 'busy', ['Retry-After' => 'Wed, 02 Dec 2026 10:00:04 GMT']), self::json(200, self::ACCOUNT));
        [$client, $clock] = self::makeClient($t);
        $client->account->get();
        self::assertBetween(4.0, 4.25, $clock->sleeps[0]);
    }
}
