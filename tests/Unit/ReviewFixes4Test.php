<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit;

use Shop2Topup\Http\HttpRequest;
use Shop2Topup\Http\HttpResponse;
use Shop2Topup\Http\TransportException;
use Shop2Topup\Tests\Unit\Support\FakeTransport;

/** Full review (2026-12-04), rulings C1, C2 and C3 for PHP (SDK_CONTRACT.md §10.20). */
final class ReviewFixes4Test extends TestCase
{
    private const MY_ID = '01912345-6789-7abc-8def-0123456789ab';
    private const WH = 'whsec_do_not_print_0123';

    /** @return list<string> */
    private static function ids(int $n): array
    {
        $ids = [];
        for ($i = 0; $i < $n; $i++) {
            $ids[] = '00000000-0000-4000-8000-' . str_pad((string) $i, 12, '0', STR_PAD_LEFT);
        }
        return $ids;
    }

    /** Answers a batch call with every asked id as a pending order. */
    private static function allFound(): \Closure
    {
        return static function (HttpRequest $req): HttpResponse {
            $asked = json_decode((string) $req->body, true)['order_ids'];
            return self::json(200, ['success' => true, 'data' => [
                'orders' => array_map(static fn ($id) => self::orderRaw(['order_id' => $id]), $asked),
                'not_found' => [],
            ]]);
        };
    }

    private static function limited(int $retryAfter): HttpResponse
    {
        return self::json(429, self::errBody('RATE_LIMIT_EXCEEDED', ['action' => 'RETRY_LATER', 'retryable' => true, 'retry_after' => $retryAfter]), ['retry-after' => (string) $retryAfter]);
    }

    /** A prepaid-code purchase as GET /orders lists it: no order id. @return array<string, mixed> */
    private static function prepaidRow(): array
    {
        return self::orderRaw(['order_id' => '', 'status' => 'completed', 'player_id' => null]);
    }

    /**
     * C1: fails if a 429 between chunks (retry_after 60 s, above maxRetryWait 30 s) ends getMany and drops the orders
     * already read, or if the chunk is not sent again after the sleep.
     */
    public function testGetManySleepsThrough429BetweenChunksAndResendsTheSameChunk(): void
    {
        $t = new FakeTransport(self::allFound(), self::allFound(), self::limited(60), self::allFound());
        [$client, $clock] = self::makeClient($t); // defaults: maxRetries 2, maxRetryWait 30 s
        $res = $client->orders->getMany(self::ids(120));
        self::assertCount(120, $res->orders);
        self::assertSame([], $res->notFound);
        self::assertCount(4, $t->calls);
        self::assertSame($t->json(2), $t->json(3), 'the chunk after the 429 is the same chunk');
        self::assertCount(20, $t->json(3)['order_ids']);
        self::assertSame([60.0], $clock->sleeps);
    }

    /** C1: fails if the first chunk stops following the normal retry rule (a 429 above maxRetryWait comes back at once). */
    public function testGetManyFirstChunk429AboveMaxRetryWaitFailsAtOnce(): void
    {
        $t = new FakeTransport(self::limited(60));
        [$client, $clock] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->orders->getMany(self::ids(120)));
        self::assertSame('RATE_LIMIT_EXCEEDED', $err->code);
        self::assertCount(1, $t->calls);
        self::assertSame([], $clock->sleeps);
    }

    /** C2: fails if a row with an empty order_id comes back as an Order, or if the server's page numbers are replaced. */
    public function testListLeavesOutRowsWithoutOrderId(): void
    {
        $t = new FakeTransport(self::json(200, ['success' => true, 'data' => [
            'orders' => [self::prepaidRow(), self::orderRaw(['order_id' => self::MY_ID])],
            'pagination' => ['page' => 1, 'limit' => 2, 'total' => 2, 'totalPages' => 1],
        ]]));
        [$client] = self::makeClient($t);
        $page = $client->orders->list(limit: 2);
        self::assertCount(1, $page->orders);
        self::assertSame(self::MY_ID, $page->orders[0]->id);
        self::assertSame([1, 2, 2, 1], [$page->page, $page->limit, $page->total, $page->totalPages]);
    }

    /** C2: fails if listAll yields a row without an order id, or stops at a page whose rows were all left out. */
    public function testListAllSkipsRowsWithoutOrderIdAndGoesOnPastAFilteredPage(): void
    {
        $t = new FakeTransport(
            self::json(200, ['success' => true, 'data' => [
                'orders' => [self::prepaidRow()],
                'pagination' => ['page' => 1, 'limit' => 1, 'total' => 2, 'totalPages' => 2],
            ]]),
            self::json(200, ['success' => true, 'data' => [
                'orders' => [self::orderRaw(['order_id' => self::MY_ID])],
                'pagination' => ['page' => 2, 'limit' => 1, 'total' => 2, 'totalPages' => 2],
            ]])
        );
        [$client] = self::makeClient($t);
        $ids = [];
        foreach ($client->orders->listAll(limit: 1) as $o) {
            $ids[] = $o->id;
        }
        self::assertSame([self::MY_ID], $ids);
        self::assertCount(2, $t->calls);
    }

    /** C3: fails if the transport exception's cause reaches details['cause'] with the key or the webhook secret in it. */
    public function testTransportCauseIsRedactedLikeTheMessage(): void
    {
        $cause = 'curl_7 Bearer ' . self::KEY . ' secret ' . self::KEY_SECRET . ' wh ' . self::WH;
        $t = new FakeTransport(
            new TransportException('fetch failed', false, $cause),
            new TransportException('fetch failed', false, $cause),
            new TransportException('fetch failed', false, $cause)
        );
        [$client] = self::makeClient($t, null, ['webhookSecret' => self::WH]);
        $err = $this->catchErr(fn () => $client->account->get());
        self::assertSame('CONNECTION_ERROR', $err->code);
        self::assertIsString($err->details['cause'] ?? null);
        self::assertStringContainsString('curl_7', $err->details['cause']);
        foreach ([(string) json_encode($err->details), print_r($err, true), var_export($err->details, true)] as $d) {
            self::assertStringNotContainsString(self::KEY_SECRET, $d);
            self::assertStringNotContainsString(self::WH, $d);
        }
    }
}
