<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit;

use Shop2Topup\Http\TransportException;
use Shop2Topup\Shop2TopupException;
use Shop2Topup\Tests\Unit\Support\FakeTransport;

final class ErrorsTest extends TestCase
{
    public function testEveryContractFieldFromAServerErrorBody(): void
    {
        $body = [
            'success' => false,
            'error' => ['code' => 'MISSING_REQUIRED_FIELD', 'message' => 'Required field is missing', 'action' => 'FIX_INPUT', 'retryable' => false, 'retry_after' => null, 'details' => ['field' => 'player_id']],
        ];
        $t = new FakeTransport(self::json(400, $body));
        [$client] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->orders->buy(packId: 1, expectedPrice: '1.000000', fields: [], orderId: self::ORDER_ID));
        self::assertInstanceOf(\RuntimeException::class, $err);
        self::assertSame('MISSING_REQUIRED_FIELD', $err->code);
        self::assertSame('MISSING_REQUIRED_FIELD', $err->getCode());
        self::assertSame('Required field is missing', $err->message);
        self::assertSame('Required field is missing', $err->getMessage());
        self::assertSame('FIX_INPUT', $err->action);
        self::assertFalse($err->retryable);
        self::assertNull($err->retryAfter);
        self::assertSame(400, $err->status);
        self::assertSame(['field' => 'player_id'], $err->details);
        self::assertSame(self::ORDER_ID, $err->orderId);
        self::assertNull($err->order);
        self::assertSame($body, $err->raw);
        self::assertNull($err->availableQuantity);
        self::assertSame(['FIX_INPUT', false, null, 400, ['field' => 'player_id'], self::ORDER_ID, null], [
            $err->getAction(), $err->isRetryable(), $err->getRetryAfter(), $err->getStatus(), $err->getDetails(), $err->getOrderId(), $err->getOrder(),
        ]);
        self::assertTrue(isset($err->action));
        self::assertFalse(isset($err->retryAfter));
        self::assertCount(1, $t->calls, 'a 400 is never retried');
    }

    public function testFieldsAreReadOnly(): void
    {
        $err = Shop2TopupException::sdk('X', 'x');
        $this->expectException(\Error::class);
        $err->action = 'TOP_UP';
    }

    public function testPlayerCheckQuota429QuotaFieldsLandInDetailsThrownAtOnce(): void
    {
        $quota = [
            'success' => false,
            'error' => ['code' => 'RATE_LIMIT_EXCEEDED', 'message' => 'Player validation rate limit exceeded', 'action' => 'RETRY_LATER', 'retryable' => true, 'retry_after' => 5400, 'limit' => 200, 'current' => 200, 'remaining' => 0, 'reset_at' => 1718496000, 'reset_in_seconds' => 5400],
        ];
        $t = new FakeTransport(self::json(429, $quota, ['retry-after' => '5400']));
        [$client, $clock] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->players->check(packId: 1, playerId: '1'));
        self::assertSame('RATE_LIMIT_EXCEEDED', $err->code);
        self::assertSame(429, $err->status);
        self::assertTrue($err->retryable);
        self::assertSame(5400, $err->retryAfter);
        self::assertTrue($err->isRateLimited());
        self::assertSame(['limit' => 200, 'current' => 200, 'remaining' => 0, 'reset_at' => 1718496000, 'reset_in_seconds' => 5400], $err->details);
        self::assertCount(1, $t->calls);
        self::assertSame([], $clock->sleeps);
    }

    public function testDetailsMergedErrorDetailsWinsAvailableQuantityFromMaxQuantity(): void
    {
        $t = new FakeTransport(
            self::json(400, ['success' => false, 'error' => ['code' => 'INSUFFICIENT_STOCK', 'message' => 'Fewer units', 'action' => 'FIX_INPUT', 'retryable' => false, 'retry_after' => null, 'max_quantity' => 2]]),
            self::json(400, ['success' => false, 'error' => ['code' => 'REGION_MISMATCH', 'message' => 'm', 'action' => 'CHOOSE_OTHER', 'retryable' => false, 'retry_after' => null, 'player_region' => 'BR', 'player_name' => 'ProGamer99']]),
            self::json(400, ['success' => false, 'error' => ['code' => 'INSUFFICIENT_STOCK', 'message' => 'm', 'action' => 'FIX_INPUT', 'retryable' => false, 'retry_after' => null, 'max_quantity' => 9, 'details' => ['max_quantity' => 3, 'field' => 'quantity']]]),
            self::json(400, ['success' => false, 'error' => ['code' => 'SOMETHING', 'message' => 'm', 'details' => 'a plain string']])
        );
        [$client] = self::makeClient($t);
        $buy = fn () => $client->orders->buy(packId: 1, quantity: 3, expectedPrice: '1.000000', orderId: self::ORDER_ID);
        $stock = $this->catchErr($buy);
        self::assertSame('INSUFFICIENT_STOCK', $stock->code);
        self::assertSame(['max_quantity' => 2], $stock->details);
        self::assertSame(2, $stock->availableQuantity);
        self::assertTrue($stock->isOutOfStock());

        $region = $this->catchErr(fn () => $client->players->check(packId: 1, playerId: '1'));
        self::assertSame('REGION_MISMATCH', $region->code);
        self::assertSame('CHOOSE_OTHER', $region->action);
        self::assertSame(['player_region' => 'BR', 'player_name' => 'ProGamer99'], $region->details);

        $both = $this->catchErr($buy);
        self::assertSame(['max_quantity' => 3, 'field' => 'quantity'], $both->details);
        self::assertSame(3, $both->availableQuantity);

        $plain = $this->catchErr(fn () => $client->account->get());
        self::assertSame(['details' => 'a plain string'], $plain->details, 'a non-object error.details is kept under details.details');
    }

    public function testPriceIncreasedHelpers(): void
    {
        $t = new FakeTransport(self::json(400, ['success' => false, 'error' => ['code' => 'PRICE_INCREASED', 'message' => 'Price has increased', 'action' => 'FIX_INPUT', 'retryable' => false, 'retry_after' => null, 'details' => ['current_unit_price' => '0.980000', 'expected_unit_price' => '0.950000']]]));
        [$client] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->orders->buy(packId: 999, expectedPrice: '0.950000', fields: ['player_id' => '1']));
        self::assertTrue($err->isPriceIncreased());
        self::assertSame('0.980000', $err->currentPrice);
        self::assertSame('0.950000', $err->expectedPrice);
        self::assertSame('0.980000', $err->getCurrentPrice());
        self::assertFalse($err->isInsufficientBalance());
    }

    public function testPriceIncreasedWithANumberCurrentPriceStaysExact(): void
    {
        $t = new FakeTransport(self::rawJson(400, '{"success":false,"error":{"code":"PRICE_INCREASED","message":"m","action":"FIX_INPUT","retryable":false,"retry_after":null,"details":{"current_unit_price":0.1,"expected_unit_price":"0.09"}}}'));
        [$client] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->orders->buy(packId: 1, expectedPrice: '0.090000'));
        self::assertSame('0.100000', $err->currentPrice);
        self::assertSame('0.090000', $err->expectedPrice);
    }

    public function testHelpers(): void
    {
        $mk = static fn (string $code) => Shop2TopupException::sdk($code, $code);
        self::assertTrue($mk('INSUFFICIENT_BALANCE')->isInsufficientBalance());
        self::assertTrue($mk('PLAYER_NOT_FOUND')->isPlayerNotFound());
        self::assertTrue($mk('OUT_OF_STOCK')->isOutOfStock());
        self::assertTrue($mk('INSUFFICIENT_STOCK')->isOutOfStock());
        self::assertFalse($mk('PRODUCT_UNAVAILABLE')->isOutOfStock());
        self::assertTrue($mk('RATE_LIMIT_EXCEEDED')->isRateLimited());
        self::assertFalse($mk('PLAYER_BUSY')->isRateLimited());
        self::assertTrue($mk('X')->is('X'));
        self::assertFalse($mk('X')->is('Y'));
        self::assertSame([], $mk('X')->details);
        self::assertNull($mk('X')->currentPrice);
    }

    public function testUnknownServerCodePassesThroughMissingActionFallsBackToCatalogThenStatus(): void
    {
        $t = new FakeTransport(
            self::json(400, ['success' => false, 'error' => ['code' => 'BRAND_NEW_CODE', 'message' => 'new', 'action' => 'CHOOSE_OTHER', 'retryable' => false, 'retry_after' => null]]),
            self::json(400, ['success' => false, 'error' => ['code' => 'INSUFFICIENT_BALANCE', 'message' => 'low']]),
            self::json(418, ['success' => false, 'error' => ['code' => 'TEAPOT', 'message' => 'tea']]),
            self::json(502, ['success' => false, 'error' => ['code' => 'GATEWAY_THING', 'message' => 'gw']]),
        );
        [$client] = self::makeClient($t, null, ['maxRetries' => 0]);
        $a = $this->catchErr(fn () => $client->account->get());
        self::assertSame('BRAND_NEW_CODE', $a->code);
        self::assertSame('CHOOSE_OTHER', $a->action);
        $none = Shop2TopupException::fromBody(self::errBody('OUT_OF_STOCK', ['action' => 'NONE']), 400, null);
        self::assertSame('NONE', $none?->action, 'NONE kept unchanged, not the catalog action');
        $novel = Shop2TopupException::fromBody(self::errBody('OUT_OF_STOCK', ['action' => 'ASK_THE_MOON']), 400, null);
        self::assertSame('ASK_THE_MOON', $novel?->action, 'an unknown action string is kept unchanged');
        $b = $this->catchErr(fn () => $client->account->get());
        self::assertSame('TOP_UP', $b->action);
        self::assertFalse($b->retryable);
        $c = $this->catchErr(fn () => $client->account->get());
        self::assertSame('CONTACT_SUPPORT', $c->action);
        self::assertFalse($c->retryable);
        $d = $this->catchErr(fn () => $client->account->get());
        self::assertSame('RETRY_LATER', $d->action);
        self::assertTrue($d->retryable);
    }

    public function testRetryAfterComesFromTheHeaderWhenTheBodyHasNone(): void
    {
        $t = new FakeTransport(self::json(409, ['success' => false, 'error' => ['code' => 'SOMETHING', 'message' => 'm', 'action' => 'CONTACT_SUPPORT', 'retryable' => false, 'retry_after' => null]], ['retry-after' => '7']));
        [$client] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->account->get());
        self::assertSame(7, $err->retryAfter);
        self::assertCount(1, $t->calls, 'not retryable → no retry');
    }

    public function testSdkMadeCodesCarryTheContractActionAndRetryable(): void
    {
        $down = static fn () => new TransportException('Could not resolve host: api.test', false, 'curl_6');
        $t = new FakeTransport($down, $down, $down);
        [$client] = self::makeClient($t);
        $conn = $this->catchErr(fn () => $client->account->get());
        self::assertSame(['CONNECTION_ERROR', 'RETRY_SOON', true, 0, null], [$conn->code, $conn->action, $conn->retryable, $conn->status, $conn->retryAfter]);
        self::assertSame(['cause' => 'curl_6'], $conn->details);
        $price = $this->catchErr(fn () => $client->orders->buy(packId: 1));
        self::assertSame(['MISSING_EXPECTED_PRICE', 'FIX_INPUT', false], [$price->code, $price->action, $price->retryable]);
    }

    public function testOrderMayExistTrueWhenTheCallMayHaveReachedTheServer(): void
    {
        $down = static fn () => new TransportException('Empty reply from server', false, 'curl_52');
        $t = new FakeTransport(
            $down, $down, $down,
            'hang', 'hang', 'hang',
            self::text(200, 'not json'),
            self::json(503, self::errBody('SERVICE_UNAVAILABLE', ['action' => 'RETRY_LATER', 'retryable' => true])),
            self::json(400, self::errBody('INSUFFICIENT_BALANCE', ['action' => 'TOP_UP'])),
            self::json(404, self::errBody('ORDER_NOT_FOUND')),
            self::json(400, self::errBody('OUT_OF_STOCK', ['action' => 'RETRY_LATER', 'retryable' => true]))
        );
        [$client] = self::makeClient($t, null, ['maxRetries' => 2]);
        $buy = fn () => $client->orders->buy(packId: 1, expectedPrice: '1.000000', fields: ['player_id' => '1']);
        $mayExist = [
            'CONNECTION_ERROR' => $this->catchErr($buy),
            'TIMEOUT' => $this->catchErr($buy),
            'UNEXPECTED_RESPONSE' => $this->catchErr($buy),
        ];
        [$client5xx] = self::makeClient($t, null, ['maxRetries' => 0]);
        $mayExist['SERVICE_UNAVAILABLE'] = $this->catchErr(fn () => $client5xx->orders->buy(packId: 1, expectedPrice: '1.000000'));
        $mayExist['DUPLICATE_ORDER'] = Shop2TopupException::fromBody(self::errBody('DUPLICATE_ORDER', ['action' => 'CHECK_ORDER']), 409, null);
        $mayExist['WAIT_TIMEOUT'] = Shop2TopupException::sdk('WAIT_TIMEOUT', 'still pending');
        foreach ($mayExist as $code => $e) {
            self::assertNotNull($e);
            self::assertSame($code, $e->code);
            self::assertTrue($e->orderMayExist(), $code . ' → the order may exist');
        }

        $refused = [
            $this->catchErr(fn () => $client5xx->orders->buy(packId: 1, expectedPrice: '1.000000')),
            $this->catchErr(fn () => $client5xx->orders->get(self::ORDER_ID)),
            $this->catchErr(fn () => $client5xx->orders->buy(packId: 1, expectedPrice: '1.000000')),
            $this->catchErr(fn () => $client5xx->orders->buy(packId: 1)),
            $this->catchErr(fn () => $client5xx->orders->buy(packId: 1, expectedPrice: '1.000000', quantity: 0)),
            $this->catchErr(fn () => $client5xx->orders->buy(packId: 1, expectedPrice: '1.000000', orderId: 'x')),
        ];
        self::assertSame(
            ['INSUFFICIENT_BALANCE', 'ORDER_NOT_FOUND', 'OUT_OF_STOCK', 'MISSING_EXPECTED_PRICE', 'INVALID_QUANTITY', 'INVALID_UUID_FORMAT'],
            array_map(static fn ($e) => $e->code, $refused)
        );
        foreach ($refused as $e) {
            self::assertFalse($e->orderMayExist(), $e->code . ' → refused, no order');
        }
        self::assertSame(0, $t->remaining());
    }

    public function testAnyOtherExceptionFromACustomTransportIsAConnectionError(): void
    {
        $boom = static fn () => new \RuntimeException('socket closed');
        $t = new FakeTransport($boom, $boom, $boom);
        [$client] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->account->get());
        self::assertSame('CONNECTION_ERROR', $err->code);
        self::assertCount(3, $t->calls);
    }
}
