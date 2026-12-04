<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit;

use Shop2Topup\Http\HttpRequest;
use Shop2Topup\Http\HttpResponse;
use Shop2Topup\Http\TransportException;
use Shop2Topup\Tests\Unit\Support\FakeTransport;

final class OrdersTest extends TestCase
{
    private const MY_ID = '01912345-6789-7abc-8def-0123456789ab';

    /** @param array<string, mixed> $order */
    private static function created(array $order): HttpResponse
    {
        return self::json(201, ['success' => true, 'data' => ['success' => true, 'data' => $order]]);
    }

    private static function duplicate(): HttpResponse
    {
        return self::json(409, self::errBody('DUPLICATE_ORDER', ['action' => 'CHECK_ORDER', 'message' => 'Order with this order_id already exists']));
    }

    private static function sentId(HttpRequest $req): string
    {
        $body = json_decode((string) $req->body, true);
        return is_array($body) ? (string) $body['order_id'] : '';
    }

    public function testBuyEnvelopeQuirkExactBodyPriceUnchangedFieldsStringifiedUuidV4Made(): void
    {
        $t = new FakeTransport(static fn (HttpRequest $req) => self::created(self::orderRaw(['order_id' => self::sentId($req)])));
        [$client] = self::makeClient($t);
        $order = $client->orders->buy(packId: 999, quantity: 2, expectedPrice: '0.950000', fields: ['player_id' => 123456789, 'server' => 'Asia', 'skip' => null]);
        $sent = $t->json(0);
        self::assertIsArray($sent);
        self::assertSame('/orders/create', $t->path(0));
        self::assertSame('POST', $t->calls[0]->method);
        self::assertMatchesRegularExpression(self::UUID_V4, $sent['order_id']);
        self::assertSame(
            '{"order_id":"' . $sent['order_id'] . '","sub_category_id":999,"quantity":2,"requirements":{"player_id":"123456789","server":"Asia"},"expected_unit_price":"0.950000"}',
            $t->calls[0]->body,
            'exact body bytes'
        );
        self::assertSame($sent['order_id'], $order->id);
        self::assertSame('pending', $order->status);
        self::assertFalse($order->isFinished);
        self::assertSame('0.950000', $order->charged);
        self::assertFalse($order->alreadyExisted);
        self::assertSame('FF 100 Diamonds', $order->packName);
    }

    public function testBuyCallerOrderIdUsedGiftCardEmptyFieldsDefaultQuantity(): void
    {
        $t = new FakeTransport(self::created(self::orderRaw(['order_id' => self::MY_ID, 'player_id' => '', 'player_name' => null])));
        [$client] = self::makeClient($t);
        $order = $client->orders->buy(orderId: self::MY_ID, packId: 5, expectedPrice: '9.500000', fields: []);
        $sent = $t->json(0);
        self::assertIsArray($sent);
        self::assertSame(self::MY_ID, $sent['order_id']);
        self::assertSame(1, $sent['quantity']);
        self::assertStringContainsString('"requirements":{}', (string) $t->calls[0]->body, 'empty fields sent as an object');
        self::assertNull($order->playerId);
        self::assertNull($order->playerName);
    }

    public function testBuyLocalRefusalsMakeZeroHttpCalls(): void
    {
        $t = new FakeTransport();
        [$client] = self::makeClient($t);
        $cases = [
            [['packId' => 1], 'MISSING_EXPECTED_PRICE'],
            [['packId' => 1, 'expectedPrice' => null], 'MISSING_EXPECTED_PRICE'],
            [['packId' => 1, 'expectedPrice' => 0.95], 'MISSING_EXPECTED_PRICE'],
            [['packId' => 1, 'expectedPrice' => 1], 'MISSING_EXPECTED_PRICE'],
            [['packId' => 1, 'expectedPrice' => 'abc'], 'MISSING_EXPECTED_PRICE'],
            [['packId' => 1, 'expectedPrice' => ''], 'MISSING_EXPECTED_PRICE'],
            [['packId' => 1, 'expectedPrice' => '-1.000000'], 'MISSING_EXPECTED_PRICE'],
            [['packId' => 1, 'expectedPrice' => '1e3'], 'MISSING_EXPECTED_PRICE'],
            [['packId' => 1, 'expectedPrice' => '1.000000', 'quantity' => 0], 'INVALID_QUANTITY'],
            [['packId' => 1, 'expectedPrice' => '1.000000', 'quantity' => 1.5], 'INVALID_QUANTITY'],
            [['packId' => 1, 'expectedPrice' => '1.000000', 'quantity' => '2'], 'INVALID_QUANTITY'],
            [['packId' => 1, 'expectedPrice' => '1.000000', 'orderId' => 'order-1'], 'INVALID_UUID_FORMAT'],
            [['packId' => 1, 'expectedPrice' => '1.000000', 'orderId' => 42], 'INVALID_UUID_FORMAT'],
            [['packId' => 1, 'expectedPrice' => '1.000000', 'fields' => ['tags' => ['a']]], 'INVALID_PARAMETER_FORMAT'],
            [['packId' => 1, 'expectedPrice' => '1.000000', 'fields' => ['a', 'b']], 'INVALID_PARAMETER_FORMAT'],
        ];
        foreach ($cases as [$params, $code]) {
            $err = $this->catchErr(fn () => $client->orders->buy(...$params));
            self::assertSame($code, $err->code, (string) json_encode($params));
            self::assertSame('FIX_INPUT', $err->action);
            self::assertFalse($err->retryable);
            self::assertSame(0, $err->status);
        }
        $field = $this->catchErr(fn () => $client->orders->buy(packId: 1, expectedPrice: '1.000000', fields: ['tags' => ['a']], orderId: self::MY_ID));
        self::assertSame(['field' => 'tags'], $field->details);
        self::assertSame(self::MY_ID, $field->orderId);
        self::assertCount(0, $t->calls);
    }

    public function testBuyTimeoutThenDuplicateOrderReadsTheExistingOrder(): void
    {
        $t = new FakeTransport(
            'hang',
            self::duplicate(),
            static fn (HttpRequest $req) => self::json(200, ['success' => true, 'data' => self::orderRaw(['order_id' => basename((string) parse_url($req->url, PHP_URL_PATH)), 'status' => 'pending'])])
        );
        [$client, $clock] = self::makeClient($t, null, ['timeout' => 0.03]);
        $order = $client->orders->buy(packId: 999, expectedPrice: '0.950000', fields: ['player_id' => '1']);
        self::assertCount(3, $t->calls);
        [$first, $second, $read] = $t->calls;
        self::assertSame('/orders/create', $t->path(0));
        self::assertSame('/orders/create', $t->path(1));
        self::assertSame($first->body, $second->body, 'byte-identical body on every attempt');
        $id = self::sentId($first);
        self::assertSame($id, self::sentId($second));
        self::assertSame('GET', $read->method);
        self::assertSame(self::BASE . '/orders/' . $id, $read->url);
        self::assertSame($id, $order->id);
        self::assertTrue($order->alreadyExisted);
        self::assertCount(1, $clock->sleeps);
    }

    public function testBuy500TransportErrorThenSuccessSameIdIdenticalBody(): void
    {
        $t = new FakeTransport(
            self::json(500, self::errBody('INTERNAL_ERROR', ['action' => 'RETRY_LATER', 'retryable' => true, 'retry_after' => 1])),
            new TransportException('Connection reset by peer', false, 'curl_56'),
            static fn (HttpRequest $req) => self::created(self::orderRaw(['order_id' => self::sentId($req)]))
        );
        [$client] = self::makeClient($t);
        $order = $client->orders->buy(packId: 999, expectedPrice: '0.950000', fields: ['player_id' => '1']);
        self::assertCount(3, $t->calls);
        self::assertCount(1, array_unique(array_map(static fn ($c) => $c->body, $t->calls)));
        self::assertSame(self::sentId($t->calls[0]), $order->id);
        self::assertFalse($order->alreadyExisted);
    }

    public function testBuyDuplicateOnFirstAttemptReturnsExistingOrder(): void
    {
        $t = new FakeTransport(self::duplicate(), self::json(200, ['success' => true, 'data' => self::orderRaw(['order_id' => self::MY_ID, 'status' => 'completed'])]));
        [$client] = self::makeClient($t);
        $order = $client->orders->buy(orderId: self::MY_ID, packId: 1, expectedPrice: '1.000000');
        self::assertSame(self::MY_ID, $order->id);
        self::assertSame('completed', $order->status);
        self::assertTrue($order->alreadyExisted);
        self::assertCount(2, $t->calls);
    }

    public function testBuyDuplicateAndTheReadFailsThrowsTheReadErrorWithOrderId(): void
    {
        $t = new FakeTransport(self::duplicate(), self::json(404, self::errBody('ORDER_NOT_FOUND')));
        [$client] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->orders->buy(orderId: self::MY_ID, packId: 1, expectedPrice: '1.000000'));
        self::assertSame('ORDER_NOT_FOUND', $err->code);
        self::assertSame(404, $err->status);
        self::assertSame(self::MY_ID, $err->orderId);
        self::assertTrue($err->orderMayExist(), 'the server just said the order exists: never make a new orderId');
    }

    public function testAPlainGetOrderNotFoundDoesNotClaimTheOrderMayExist(): void
    {
        $t = new FakeTransport(self::json(404, self::errBody('ORDER_NOT_FOUND')));
        [$client] = self::makeClient($t);
        self::assertFalse($this->catchErr(fn () => $client->orders->get(self::MY_ID))->orderMayExist());
    }

    public function testBuyNoRetryOn400ErrorCarriesTheSdkMadeOrderId(): void
    {
        $t = new FakeTransport(self::json(400, self::errBody('INSUFFICIENT_BALANCE', ['action' => 'TOP_UP'])));
        [$client, $clock] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->orders->buy(packId: 1, expectedPrice: '1.000000', fields: ['player_id' => '1']));
        self::assertSame('INSUFFICIENT_BALANCE', $err->code);
        self::assertTrue($err->isInsufficientBalance());
        self::assertSame(self::sentId($t->calls[0]), $err->orderId);
        self::assertCount(1, $t->calls);
        self::assertSame([], $clock->sleeps);
    }

    public function testBuy2xxWithoutTheOrderIsUnexpectedResponseWithOrderId(): void
    {
        $t = new FakeTransport(self::json(201, ['success' => true, 'data' => ['success' => true]]));
        [$client] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->orders->buy(orderId: self::MY_ID, packId: 1, expectedPrice: '1.000000'));
        self::assertSame('UNEXPECTED_RESPONSE', $err->code);
        self::assertSame(self::MY_ID, $err->orderId);
        self::assertCount(1, $t->calls);
    }

    public function testBuyReadsTheOrderAtDataWhenTheDoubleEnvelopeIsGone(): void
    {
        $t = new FakeTransport(self::json(201, ['success' => true, 'data' => self::orderRaw(['order_id' => self::MY_ID])]));
        [$client] = self::makeClient($t);
        self::assertSame(self::MY_ID, $client->orders->buy(orderId: self::MY_ID, packId: 1, expectedPrice: '1.000000')->id);
    }

    public function testGetUnitsCodesSummaryMappedDeprecatedFieldsOnlyInRaw(): void
    {
        $t = new FakeTransport(
            self::json(200, ['success' => true, 'data' => self::orderRaw([
                'order_id' => self::MY_ID,
                'status' => 'partial',
                'quantity' => 2,
                'charged_amount' => '1.900000',
                'sub_transactions' => [
                    ['id' => 1, 'status' => 'completed', 'player_id' => '1', 'player_name' => 'P', 'amount' => '0.950000', 'created_at' => '2026-12-02T10:00:00Z', 'completed_at' => '2026-12-02T10:00:05Z', 'retry_count' => 0, 'max_retries' => 0],
                    ['id' => 2, 'status' => 'refunded', 'player_id' => '1', 'player_name' => 'P', 'amount' => '0.950000', 'created_at' => '2026-12-02T10:00:00Z', 'completed_at' => '2026-12-02T12:00:00Z', 'retry_count' => 0, 'max_retries' => 0],
                ],
                'sub_transaction_summary' => ['total' => 2, 'completed' => 1, 'failed' => 0, 'pending' => 0, 'processing' => 0, 'retrying' => 0, 'refunded' => 1],
            ])]),
            self::json(200, ['success' => true, 'data' => self::orderRaw([
                'order_id' => self::MY_ID,
                'status' => 'completed',
                'vouchers' => [['code' => 'XXXX-1', 'serial_number' => 'SN1', 'expiry_date' => '2026-12-31T00:00:00Z'], ['code' => 'XXXX-2', 'serial_number' => null, 'expiry_date' => null]],
            ])]),
            self::json(404, self::errBody('ORDER_NOT_FOUND'))
        );
        [$client] = self::makeClient($t);
        $partial = $client->orders->get(self::MY_ID);
        self::assertSame('partial', $partial->status);
        self::assertTrue($partial->isFinished);
        self::assertNotNull($partial->summary);
        self::assertSame([2, 1, 0, 1], [$partial->summary->total, $partial->summary->completed, $partial->summary->pending, $partial->summary->refunded]);
        self::assertSame(
            [[1, 'completed', '0.950000', '2026-12-02T10:00:05+00:00'], [2, 'refunded', '0.950000', '2026-12-02T12:00:00+00:00']],
            array_map(static fn ($u) => [$u->n, $u->status, $u->amount, $u->finishedAt?->format(DATE_ATOM)], $partial->units)
        );
        self::assertFalse(property_exists($partial->units[0], 'retryCount'));
        self::assertSame(0, $partial->units[0]->raw['retry_count']);
        self::assertNotNull($partial->createdAt);
        self::assertSame('UTC', $partial->createdAt->getTimezone()->getName());

        $gift = $client->orders->get(self::MY_ID);
        self::assertSame(
            [['XXXX-1', 'SN1', '2026-12-31T00:00:00+00:00'], ['XXXX-2', null, null]],
            array_map(static fn ($c) => [$c->code, $c->serial, $c->expiresAt?->format(DATE_ATOM)], $gift->codes)
        );
        $err = $this->catchErr(fn () => $client->orders->get(self::MY_ID));
        self::assertSame('ORDER_NOT_FOUND', $err->code);
        self::assertSame(self::MY_ID, $err->orderId);
        $bad = $this->catchErr(fn () => $client->orders->get('../account'));
        self::assertSame('INVALID_UUID_FORMAT', $bad->code);
        self::assertCount(3, $t->calls);
    }

    public function testGetManySplitsIntoCallsOf50AndMergesOrdersAndNotFound(): void
    {
        $ids = [];
        for ($i = 0; $i < 120; $i++) {
            $ids[] = '00000000-0000-4000-8000-' . str_pad((string) $i, 12, '0', STR_PAD_LEFT);
        }
        $reply = static function (HttpRequest $req): HttpResponse {
            $asked = json_decode((string) $req->body, true)['order_ids'];
            return self::json(200, ['success' => true, 'data' => [
                'orders' => array_map(static fn ($id) => self::orderRaw(['order_id' => $id]), array_slice($asked, 1)),
                'not_found' => [$asked[0]],
            ]]);
        };
        $t = new FakeTransport($reply, $reply, $reply);
        [$client] = self::makeClient($t);
        $res = $client->orders->getMany($ids);
        self::assertSame([50, 50, 20], array_map(static fn ($c) => count(json_decode((string) $c->body, true)['order_ids']), $t->calls));
        self::assertCount(117, $res->orders);
        self::assertSame([$ids[0], $ids[50], $ids[100]], $res->notFound);
        $empty = $client->orders->getMany([]);
        self::assertSame([[], []], [$empty->orders, $empty->notFound]);
        self::assertCount(3, $t->calls);
        $bad = $this->catchErr(fn () => $client->orders->getMany([self::ORDER_ID, 42]));
        self::assertSame('INVALID_ORDER_IDS_FORMAT', $bad->code);
    }

    public function testListQueryNamesAndPaginationMapping(): void
    {
        $t = new FakeTransport(self::json(200, ['success' => true, 'data' => ['orders' => [self::orderRaw(['status' => 'completed'])], 'pagination' => ['page' => 1, 'limit' => 2, 'total' => 7, 'totalPages' => 4]]]));
        [$client] = self::makeClient($t);
        $page = $client->orders->list(status: 'completed', limit: 2, page: 1, from: new \DateTimeImmutable('2026-01-01T00:00:00Z'), to: '2026-12-31T23:59:59Z');
        self::assertSame('/endpoints/v1/orders', parse_url($t->calls[0]->url, PHP_URL_PATH));
        self::assertSame([
            'page' => '1',
            'limit' => '2',
            'status' => 'completed',
            'created_after' => '2026-01-01T00:00:00.000Z',
            'created_before' => '2026-12-31T23:59:59Z',
        ], $t->query(0));
        self::assertSame('completed', $page->orders[0]->status);
        self::assertSame([1, 2, 7, 4], [$page->page, $page->limit, $page->total, $page->totalPages]);
    }

    public function testListAllWalksPagesLazilyA429BetweenPagesSleepsRetryAfter(): void
    {
        $pageOf = static fn (int $n, int $total) => self::json(200, ['success' => true, 'data' => [
            'orders' => [self::orderRaw(['order_id' => '00000000-0000-4000-8000-00000000000' . $n])],
            'pagination' => ['page' => $n, 'limit' => 1, 'total' => $total, 'totalPages' => $total],
        ]]);
        $t = new FakeTransport($pageOf(1, 3), self::json(429, self::errBody('RATE_LIMIT_EXCEEDED', ['retryable' => true, 'retry_after' => 50])), $pageOf(2, 3), $pageOf(3, 3));
        [$client, $clock] = self::makeClient($t, null, ['maxRetries' => 0]);
        $gen = $client->orders->listAll(status: 'completed', limit: 1);
        self::assertInstanceOf(\Generator::class, $gen);
        self::assertCount(0, $t->calls, 'lazy: nothing fetched before iteration');
        $ids = [];
        foreach ($gen as $o) {
            $ids[] = substr($o->id, -1);
        }
        self::assertSame(['1', '2', '3'], $ids);
        self::assertCount(4, $t->calls);
        self::assertSame([50.0], $clock->sleeps);
        self::assertSame('3', $t->query(3)['page']);
        self::assertSame('1', $t->query(0)['limit']);

        $t2 = new FakeTransport(self::json(200, ['success' => true, 'data' => ['orders' => [], 'pagination' => ['page' => 1, 'limit' => 100, 'total' => 0, 'totalPages' => 0]]]));
        [$c2] = self::makeClient($t2);
        self::assertSame([], iterator_to_array($c2->orders->listAll()));
        self::assertSame('100', $t2->query(0)['limit'], 'listAll defaults to 100 per page');
    }

    public function testUnexpectedResponseNonJson200KeepsStatusAndFirst500Chars(): void
    {
        $t = new FakeTransport(self::text(200, str_repeat('x', 2000)));
        [$client] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->orders->get(self::MY_ID));
        self::assertSame('UNEXPECTED_RESPONSE', $err->code);
        self::assertSame(200, $err->status);
        self::assertSame(500, strlen($err->details['body']));
        self::assertCount(1, $t->calls);
    }
}
