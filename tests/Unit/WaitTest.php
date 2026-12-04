<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit;

use Shop2Topup\Http\HttpRequest;
use Shop2Topup\Http\HttpResponse;
use Shop2Topup\Model\Order;
use Shop2Topup\Tests\Unit\Support\FakeTransport;

final class WaitTest extends TestCase
{
    /** @param array<string, mixed> $over */
    private static function one(array $over): HttpResponse
    {
        return self::json(200, ['success' => true, 'data' => self::orderRaw(['order_id' => self::ORDER_ID] + $over)]);
    }

    private static function limited(int $retryAfter): HttpResponse
    {
        return self::json(429, self::errBody('RATE_LIMIT_EXCEEDED', ['action' => 'RETRY_LATER', 'retryable' => true, 'retry_after' => $retryAfter]), ['retry-after' => (string) $retryAfter]);
    }

    /** @return list<string> */
    private static function ids(int $n): array
    {
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = '00000000-0000-4000-8000-' . str_pad((string) $i, 12, '0', STR_PAD_LEFT);
        }
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $orders
     * @param list<string>               $notFound
     */
    private static function batch(array $orders, array $notFound = []): HttpResponse
    {
        return self::json(200, ['success' => true, 'data' => ['orders' => $orders, 'not_found' => $notFound]]);
    }

    /** @return list<string> */
    private static function askedIds(HttpRequest $req): array
    {
        return json_decode((string) $req->body, true)['order_ids'];
    }

    public function testWaitFirstCheckAfter2sThenEveryPollIntervalDefault20s(): void
    {
        $t = new FakeTransport(self::one(['status' => 'pending']), self::one(['status' => 'pending']), self::one(['status' => 'completed']));
        [$client, $clock] = self::makeClient($t);
        $t0 = $clock->now;
        $order = $client->orders->wait(self::ORDER_ID);
        self::assertSame('completed', $order->status);
        self::assertSame([2.0, 20.0, 20.0], $clock->sleeps);
        self::assertSame(42.0, $clock->now - $t0);
        self::assertCount(3, $t->calls);
    }

    public function testWaitFirstPollDelayOptionAndZeroChecksAtOnce(): void
    {
        $t = new FakeTransport(self::one(['status' => 'pending']), self::one(['status' => 'completed']));
        [$client, $clock] = self::makeClient($t);
        $client->orders->wait(self::ORDER_ID, firstPollDelay: 5, pollInterval: 7);
        self::assertSame([5.0, 7.0], $clock->sleeps);

        $t2 = new FakeTransport(self::one(['status' => 'completed']));
        [$c2, $clock2] = self::makeClient($t2);
        self::assertSame('completed', $c2->orders->wait(self::ORDER_ID, firstPollDelay: 0)->status);
        self::assertSame([], $clock2->sleeps, 'firstPollDelay 0 reads at once');

        $this->expectException(\InvalidArgumentException::class);
        $c2->orders->wait(self::ORDER_ID, firstPollDelay: -1);
    }

    public function testWaitRefundedAndPartialFinishPollIntervalBelow1sRaisedTo1s(): void
    {
        foreach (['refunded', 'partial'] as $status) {
            $t = new FakeTransport(self::one(['status' => 'pending']), self::one(['status' => $status]));
            [$client, $clock] = self::makeClient($t);
            self::assertSame($status, $client->orders->wait(self::ORDER_ID, pollInterval: 0.01)->status);
            self::assertSame([2.0, 1.0], $clock->sleeps);
        }
    }

    public function testWaitA429SleepsRetryAfterNeverEndsTheWaitNotCountedAgainstMaxRetries(): void
    {
        $t = new FakeTransport(self::limited(40), self::limited(40), self::limited(40), self::one(['status' => 'completed']));
        [$client, $clock] = self::makeClient($t, null, ['maxRetries' => 0]);
        self::assertSame('completed', $client->orders->wait(self::ORDER_ID, pollInterval: 3)->status);
        self::assertSame([2.0, 40.0, 40.0, 40.0], $clock->sleeps);
        self::assertCount(4, $t->calls);
    }

    public function testWaitTimeoutThrowsWaitTimeoutWithLastOrderAndOrderId(): void
    {
        $pending = static fn () => self::one(['status' => 'pending']);
        $t = new FakeTransport($pending, $pending, $pending, $pending, $pending);
        [$client, $clock] = self::makeClient($t);
        $t0 = $clock->now;
        $err = $this->catchErr(fn () => $client->orders->wait(self::ORDER_ID, pollInterval: 3, timeout: 10));
        self::assertSame('WAIT_TIMEOUT', $err->code);
        self::assertSame('CHECK_ORDER', $err->action);
        self::assertTrue($err->retryable);
        self::assertSame(self::ORDER_ID, $err->orderId);
        self::assertInstanceOf(Order::class, $err->order);
        self::assertSame('pending', $err->order->status);
        self::assertSame(self::ORDER_ID, $err->order->id);
        self::assertSame(10.0, $clock->now - $t0, 'never sleeps past the deadline');
        self::assertSame([2.0, 3.0, 3.0, 2.0], $clock->sleeps);
        self::assertCount(4, $t->calls, 'reads at 2, 5, 8 and 10 s');
    }

    public function testWaitOnUpdateFiresOnFirstReadAndOnEachChangeOnly(): void
    {
        $unit = static fn (string $status) => ['id' => 1, 'status' => $status, 'amount' => '1.000000', 'created_at' => '2026-12-02T10:00:00Z'];
        $t = new FakeTransport(
            self::one(['status' => 'pending', 'sub_transactions' => [$unit('pending')], 'sub_transaction_summary' => ['total' => 1, 'completed' => 0, 'pending' => 1, 'refunded' => 0]]),
            self::one(['status' => 'pending', 'sub_transactions' => [$unit('pending')], 'sub_transaction_summary' => ['total' => 1, 'completed' => 0, 'pending' => 1, 'refunded' => 0]]),
            self::one(['status' => 'completed', 'sub_transactions' => [$unit('completed')], 'sub_transaction_summary' => ['total' => 1, 'completed' => 1, 'pending' => 0, 'refunded' => 0]])
        );
        [$client] = self::makeClient($t);
        $seen = [];
        $client->orders->wait(self::ORDER_ID, pollInterval: 1, onUpdate: function (Order $o) use (&$seen): void {
            $seen[] = $o->status;
        });
        self::assertSame(['pending', 'completed'], $seen);
    }

    public function testWaitOtherErrorsEndTheWaitWithOrderId(): void
    {
        $t = new FakeTransport(self::json(404, self::errBody('ORDER_NOT_FOUND')));
        [$client] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->orders->wait(self::ORDER_ID, pollInterval: 1));
        self::assertSame('ORDER_NOT_FOUND', $err->code);
        self::assertSame(self::ORDER_ID, $err->orderId);
    }

    public function testWaitRejectsBadOptionsWithInvalidArgumentException(): void
    {
        [$client] = self::makeClient(new FakeTransport());
        $this->expectException(\InvalidArgumentException::class);
        $client->orders->wait(self::ORDER_ID, pollInterval: -1);
    }

    public function testWaitManyFirstCheckAfter2sThen30sTicksFinishedPendingNotFoundSortedOut(): void
    {
        [$a, $b, $c] = self::ids(3);
        $t = new FakeTransport(
            self::batch([self::orderRaw(['order_id' => $a, 'status' => 'completed']), self::orderRaw(['order_id' => $b, 'status' => 'pending'])], [$c]),
            self::batch([self::orderRaw(['order_id' => $b, 'status' => 'refunded'])])
        );
        [$client, $clock] = self::makeClient($t);
        $res = $client->orders->waitMany([$a, $b, $c]);
        self::assertSame([2.0, 30.0], $clock->sleeps);
        self::assertSame([[$a, 'completed'], [$b, 'refunded']], array_map(static fn ($o) => [$o->id, $o->status], $res->finished));
        self::assertSame([], $res->pending);
        self::assertSame([$c], $res->notFound);
        self::assertSame([], $res->unchecked);
        self::assertSame([$b], self::askedIds($t->calls[1]));
    }

    public function testWaitManyFirstPollDelayOption(): void
    {
        [$a] = self::ids(1);
        $t = new FakeTransport(self::batch([self::orderRaw(['order_id' => $a, 'status' => 'completed'])]));
        [$client, $clock] = self::makeClient($t);
        self::assertCount(1, $client->orders->waitMany([$a], firstPollDelay: 0.5)->finished);
        self::assertSame([0.5], $clock->sleeps);
    }

    public function testWaitManyReturnsPendingOrdersOnTimeoutNeverThrows(): void
    {
        [$a, $b] = self::ids(2);
        $both = static fn () => self::batch([self::orderRaw(['order_id' => $a, 'status' => 'completed']), self::orderRaw(['order_id' => $b, 'status' => 'pending'])]);
        $onlyB = static fn () => self::batch([self::orderRaw(['order_id' => $b, 'status' => 'pending'])]);
        $t = new FakeTransport($both, $onlyB, $onlyB, $onlyB);
        [$client, $clock] = self::makeClient($t);
        $t0 = $clock->now;
        $res = $client->orders->waitMany([$a, $b], pollInterval: 3, timeout: 10);
        self::assertSame(10.0, $clock->now - $t0);
        self::assertSame([$a], array_map(static fn ($o) => $o->id, $res->finished));
        self::assertSame([[$b, 'pending']], array_map(static fn ($o) => [$o->id, $o->status], $res->pending));
        self::assertSame([], $res->notFound);
    }

    public function testWaitMany120IdsChunksOf50OneChunkPerTickRoundRobin(): void
    {
        $all = self::ids(120);
        $reply = static fn (HttpRequest $req) => self::batch(array_map(static fn ($id) => self::orderRaw(['order_id' => $id, 'status' => 'pending']), self::askedIds($req)));
        $t = new FakeTransport($reply, $reply, $reply, $reply);
        [$client] = self::makeClient($t);
        $res = $client->orders->waitMany($all, pollInterval: 30, timeout: 92);
        $asked = array_map(static fn ($c) => self::askedIds($c), $t->calls);
        self::assertSame([50, 50, 20, 50], array_map('count', $asked));
        self::assertSame($all[0], $asked[0][0]);
        self::assertSame($all[50], $asked[1][0]);
        self::assertSame($all[100], $asked[2][0]);
        self::assertSame($all[0], $asked[3][0]);
        self::assertCount(120, $res->pending);
        self::assertCount(0, $res->unchecked);
    }

    public function testWaitManyA429SleepsRetryAfterAndKeepsWaitingUncheckedIdsReported(): void
    {
        $all = self::ids(60);
        $reply = static fn (HttpRequest $req) => self::batch(array_map(static fn ($id) => self::orderRaw(['order_id' => $id, 'status' => 'completed']), self::askedIds($req)));
        $t = new FakeTransport(self::limited(45), $reply, $reply);
        [$client, $clock] = self::makeClient($t, null, ['maxRetries' => 0]);
        $res = $client->orders->waitMany($all, pollInterval: 30);
        self::assertSame([2.0, 45.0, 30.0], $clock->sleeps);
        self::assertCount(60, $res->finished);

        $t2 = new FakeTransport($reply);
        [$c2] = self::makeClient($t2);
        $res2 = $c2->orders->waitMany($all, pollInterval: 30, timeout: 2);
        self::assertCount(50, $res2->finished);
        self::assertCount(10, $res2->unchecked);
        self::assertCount(0, $res2->pending);
    }
}
