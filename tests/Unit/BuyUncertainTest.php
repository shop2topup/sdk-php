<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit;

use Shop2Topup\Http\HttpRequest;
use Shop2Topup\Http\HttpResponse;
use Shop2Topup\Http\TransportException;
use Shop2Topup\Tests\Unit\Support\FakeTransport;

/**
 * SDK_CONTRACT.md §10.17: inside one buy() call, once an attempt had an uncertain outcome, a later refusal
 * (PRICE_INCREASED, OUT_OF_STOCK, a player error, a 429 not waited for...) can hide an order the first attempt
 * created: the server checks price, player and stock before its duplicate check. buy() must then read the order.
 */
final class BuyUncertainTest extends TestCase
{
    private const MY_ID = '01912345-6789-7abc-8def-0123456789ab';

    private static function priceIncreased(): HttpResponse
    {
        return self::json(400, self::errBody('PRICE_INCREASED', [
            'details' => ['current_unit_price' => '1.050000', 'expected_unit_price' => '0.950000'],
        ]));
    }

    private static function outOfStock(): HttpResponse
    {
        return self::json(400, self::errBody('OUT_OF_STOCK', ['action' => 'RETRY_LATER', 'retryable' => true]));
    }

    private static function readEcho(): callable
    {
        return static fn (HttpRequest $req) => self::json(200, ['success' => true, 'data' => self::orderRaw(['order_id' => basename((string) parse_url($req->url, PHP_URL_PATH))])]);
    }

    private static function sentId(HttpRequest $req): string
    {
        $body = json_decode((string) $req->body, true);
        return is_array($body) ? (string) $body['order_id'] : '';
    }

    private static function assertSameBodies(FakeTransport $t, int $n): string
    {
        for ($i = 1; $i < $n; $i++) {
            self::assertSame($t->calls[0]->body, $t->calls[$i]->body, 'byte-identical body on every attempt');
        }
        return self::sentId($t->calls[0]);
    }

    /** (a) fails if a refusal after a timeout is thrown while the order exists. */
    public function testTimeoutThenPriceIncreasedOrderExistsReturnsIt(): void
    {
        $t = new FakeTransport('hang', self::priceIncreased(), self::readEcho());
        [$client] = self::makeClient($t, null, ['timeout' => 0.03]);
        $order = $client->orders->buy(packId: 999, expectedPrice: '0.950000', fields: ['player_id' => '1']);
        self::assertCount(3, $t->calls);
        $id = self::assertSameBodies($t, 2);
        self::assertSame('GET', $t->calls[2]->method);
        self::assertSame(self::BASE . '/orders/' . $id, $t->calls[2]->url);
        self::assertSame($id, $order->id);
        self::assertTrue($order->alreadyExisted);
    }

    /** (b) fails if PRICE_INCREASED after a timeout says orderMayExist() false when the read finds nothing. */
    public function testTimeoutThenPriceIncreasedOrderNotFoundMayExistTrue(): void
    {
        $t = new FakeTransport('hang', self::priceIncreased(), self::json(404, self::errBody('ORDER_NOT_FOUND')));
        [$client] = self::makeClient($t, null, ['timeout' => 0.03]);
        $err = $this->catchErr(fn () => $client->orders->buy(packId: 999, expectedPrice: '0.950000', fields: ['player_id' => '1']));
        self::assertSame('PRICE_INCREASED', $err->code);
        self::assertCount(3, $t->calls, 'create, create, read');
        $id = self::assertSameBodies($t, 2);
        self::assertSame(400, $err->status, 'the later error is kept');
        self::assertSame($id, $err->orderId);
        self::assertTrue($err->orderMayExist(), 'forced true: the first attempt may still be committing');
        self::assertSame('1.050000', $err->currentPrice);
    }

    /** (c) fails if OUT_OF_STOCK after a 503 says orderMayExist() false when the read itself fails. */
    public function test503ThenOutOfStockReadTransportErrorMayExistTrue(): void
    {
        $reset = new TransportException('Connection reset by peer', false, 'curl_56');
        $t = new FakeTransport(self::text(503, 'down'), self::outOfStock(), $reset, $reset, $reset);
        [$client] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->orders->buy(packId: 999, expectedPrice: '0.950000', fields: ['player_id' => '1']));
        self::assertSame('OUT_OF_STOCK', $err->code);
        self::assertCount(5, $t->calls, 'create, create, three read attempts');
        $id = self::assertSameBodies($t, 2);
        self::assertSame('GET', $t->calls[2]->method);
        self::assertSame($id, $err->orderId);
        self::assertTrue($err->orderMayExist());
    }

    /** A 429 not waited for (retry_after above maxRetryWait) after a timeout also reads the order. */
    public function testTimeoutThen429NotWaitedReadsTheOrder(): void
    {
        $t = new FakeTransport('hang', self::json(429, self::errBody('RATE_LIMIT_EXCEEDED', ['action' => 'RETRY_LATER', 'retryable' => true, 'retry_after' => 5400])), self::readEcho());
        [$client] = self::makeClient($t, null, ['timeout' => 0.03]);
        $order = $client->orders->buy(orderId: self::MY_ID, packId: 1, expectedPrice: '1.000000');
        self::assertSame(self::MY_ID, $order->id);
        self::assertTrue($order->alreadyExisted);
        self::assertCount(3, $t->calls);
    }

    /** (d) fails if a first-attempt refusal (nothing uncertain before it) reads the order or claims it may exist. */
    public function testFirstAttemptPriceIncreasedUnchanged(): void
    {
        $t = new FakeTransport(self::priceIncreased());
        [$client, $clock] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->orders->buy(packId: 999, expectedPrice: '0.950000', fields: ['player_id' => '1']));
        self::assertSame('PRICE_INCREASED', $err->code);
        self::assertFalse($err->orderMayExist());
        self::assertSame(self::sentId($t->calls[0]), $err->orderId);
        self::assertCount(1, $t->calls, 'no read');
        self::assertSame([], $clock->sleeps);
    }

    /** Retries that run out on uncertain outcomes only keep today's behaviour: the last error, no read. */
    public function testOnlyUncertainOutcomesNoRead(): void
    {
        $t = new FakeTransport(self::text(503, 'down'), self::text(503, 'down'), self::text(503, 'down'));
        [$client] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->orders->buy(orderId: self::MY_ID, packId: 1, expectedPrice: '1.000000'));
        self::assertSame('UNEXPECTED_RESPONSE', $err->code);
        self::assertSame(503, $err->status);
        self::assertSame(self::MY_ID, $err->orderId);
        self::assertTrue($err->orderMayExist());
        self::assertCount(3, $t->calls, 'three creates, no read');
        self::assertSameBodies($t, 3);
    }
}
