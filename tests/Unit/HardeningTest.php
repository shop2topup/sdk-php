<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit;

use Nyholm\Psr7\Stream;
use Shop2Topup\Internal\Json;
use Shop2Topup\Shop2TopupException;
use Shop2Topup\Tests\Unit\Support\FakeTransport;
use Shop2Topup\Webhook;

/** Fixes of money review B (SDK_CONTRACT.md §10.18, §10.19). */
final class HardeningTest extends TestCase
{
    private const WH = 'whsec_do_not_print_0123';

    private static function limited(int $retryAfter): \Shop2Topup\Http\HttpResponse
    {
        return self::json(429, self::errBody('RATE_LIMIT_EXCEEDED', ['action' => 'RETRY_LATER', 'retryable' => true, 'retry_after' => $retryAfter]), ['retry-after' => (string) $retryAfter]);
    }

    /** Item 4: fails if a configured webhook secret echoed in a response body reaches the exception. */
    public function testWebhookSecretRedactedFromResponseText(): void
    {
        $t = new FakeTransport(
            self::json(400, self::errBody('INVALID_PARAMETER_FORMAT', ['message' => 'bad value ' . self::WH, 'details' => ['seen' => self::WH]])),
            self::text(400, 'proxy said ' . self::WH)
        );
        [$client] = self::makeClient($t, null, ['webhookSecret' => self::WH]);
        for ($i = 0; $i < 2; $i++) {
            $err = $this->catchErr(fn () => $client->account->get());
            $dumps = [$err->getMessage(), (string) $err, (string) json_encode($err), print_r($err, true), var_export($err->raw, true), var_export($err->details, true)];
            foreach ($dumps as $d) {
                self::assertStringNotContainsString(self::WH, $d, $err->code);
            }
        }
    }

    /** Item 6: fails if a non-integer JSON number in `raw` / error details becomes a float. */
    public function testRawNumbersWithDecimalsAreExactStrings(): void
    {
        $t = new FakeTransport(
            self::rawJson(200, '{"success":true,"data":[{"item_id":1,"name":"p","category_id":1,"price":0.950001,"in_stock":true,"product_type":"topup"}]}'),
            self::rawJson(400, '{"success":false,"error":{"code":"PRICE_INCREASED","message":"m","action":"FIX_INPUT","retryable":false,"retry_after":null,"details":{"current_unit_price":123456789012.123456,"expected_unit_price":0.10,"max_quantity":5}}}')
        );
        [$client] = self::makeClient($t);
        $pack = $client->catalog->packs()[0];
        self::assertSame('0.950001', $pack->raw['price']);
        self::assertSame('0.950001', $pack->price);
        $err = $this->catchErr(fn () => $client->orders->buy(orderId: self::ORDER_ID, packId: 1, expectedPrice: '0.100000'));
        self::assertSame('123456789012.123456', $err->details['current_unit_price']);
        self::assertSame('123456789012.123456', $err->currentPrice, 'no float on the way');
        self::assertSame('0.10', $err->details['expected_unit_price']);
        self::assertSame('0.100000', $err->expectedPrice);
        self::assertSame(5, $err->details['max_quantity'], 'integers stay ints');
        self::assertIsArray($err->raw);
        self::assertSame('123456789012.123456', $err->raw['error']['details']['current_unit_price']);
        // Text made from decoded JSON writes the numbers back exactly, as numbers.
        [, $v] = Json::decode('{"a":0.10,"b":[1.5e-7],"c":"x"}');
        self::assertSame('{"a":0.10,"b":[1.5e-7],"c":"x"}', Json::encode($v));
    }

    /** Item 8: fails if wait / waitMany poll again when Retry-After reaches past the deadline. */
    public function testWaitEndsWhenRetryAfterPassesTheDeadline(): void
    {
        $t = new FakeTransport(self::limited(60));
        [$client] = self::makeClient($t, null, ['maxRetryWait' => 65]);
        $err = $this->catchErr(fn () => $client->orders->wait(self::ORDER_ID, timeout: 7));
        self::assertSame('WAIT_TIMEOUT', $err->code);
        self::assertSame(self::ORDER_ID, $err->orderId);
        self::assertCount(1, $t->calls, 'no read at the deadline');

        $ids = ['00000000-0000-4000-8000-000000000001', '00000000-0000-4000-8000-000000000002'];
        $t2 = new FakeTransport(self::limited(60));
        [$client2] = self::makeClient($t2);
        $res = $client2->orders->waitMany($ids, timeout: 7);
        self::assertCount(1, $t2->calls, 'no batch call at the deadline');
        self::assertSame($ids, $res->unchecked);
    }

    /** §10.18: fails if an account answer without a wallet becomes a made-up zero balance. */
    public function testAccountWithoutWalletIsUnexpectedResponse(): void
    {
        foreach (['{"email":"a@b.c"}', '{"email":"a@b.c","wallet":null}', '{"email":"a@b.c","wallet":"abc"}'] as $account) {
            $t = new FakeTransport(self::rawJson(200, '{"success":true,"account":' . $account . '}'));
            [$client] = self::makeClient($t);
            $err = $this->catchErr(fn () => $client->account->get());
            self::assertSame('UNEXPECTED_RESPONSE', $err->code, $account);
            self::assertSame(200, $err->status);
            self::assertCount(1, $t->calls, 'not retried');
        }
    }

    /**
     * §10.18 (amended): UNEXPECTED_RESPONSE below 500 is never retried, except a 429 with a Retry-After header within
     * maxRetryWait. Fails if a non-JSON 403/400 with Retry-After is retried.
     */
    public function testNonJson4xxWithRetryAfterNotRetried(): void
    {
        foreach ([403, 400] as $status) {
            $t = new FakeTransport(self::text($status, 'Forbidden by proxy', ['retry-after' => '1']), self::json(200, ['success' => true, 'account' => ['email' => 'a@b.c', 'wallet' => '1.000000']]));
            [$client, $clock] = self::makeClient($t);
            $err = $this->catchErr(fn () => $client->account->get());
            self::assertSame('UNEXPECTED_RESPONSE', $err->code);
            self::assertSame($status, $err->status);
            self::assertCount(1, $t->calls, 'never retried');
            self::assertSame([], $clock->sleeps);
        }
    }

    /** Item 9: fails if a 3xx body is read as an API refusal, or a 3xx is retried. */
    public function testRedirectWithJsonEnvelopeIsUnexpectedResponseNotRetried(): void
    {
        $t = new FakeTransport(self::json(307, self::errBody('DUPLICATE_ORDER', ['action' => 'CHECK_ORDER']), ['location' => 'https://elsewhere.test/']));
        [$client] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->orders->buy(orderId: self::ORDER_ID, packId: 1, expectedPrice: '1.000000'));
        self::assertSame('UNEXPECTED_RESPONSE', $err->code);
        self::assertSame(307, $err->status);
        self::assertSame(self::ORDER_ID, $err->orderId);
        self::assertCount(1, $t->calls, 'no read, no retry');

        $t2 = new FakeTransport(self::text(302, 'moved', ['retry-after' => '1']), self::json(200, ['success' => true, 'account' => ['email' => 'a@b.c', 'wallet' => '1.000000']]));
        [$client2, $clock] = self::makeClient($t2);
        $err = $this->catchErr(fn () => $client2->account->get());
        self::assertSame('UNEXPECTED_RESPONSE', $err->code);
        self::assertSame(302, $err->status);
        self::assertCount(1, $t2->calls, 'a 3xx is never retried');
        self::assertSame([], $clock->sleeps);
    }

    /** Item 10: fails if a Stringable object (a parsed payload, a PSR-7 stream) is accepted as the raw body. */
    public function testOnlyAStringBodyIsAccepted(): void
    {
        $secret = 'whsec_string_only';
        $body = '{"event":"webhook.test","timestamp":"2026-12-02T10:00:00.000Z","data":{"message":"hi"}}';
        $sig = 'sha256=' . hash_hmac('sha256', $body, $secret);
        $now = new \DateTimeImmutable('2026-12-02T10:00:00Z');
        $stringable = new class ($body) implements \Stringable {
            public function __construct(private string $b)
            {
            }

            public function __toString(): string
            {
                return $this->b;
            }
        };
        foreach ([$stringable, Stream::create($body)] as $object) {
            try {
                Webhook::verify($object, $sig, secret: $secret, now: $now);
                self::fail('an object body must be refused');
            } catch (Shop2TopupException $e) {
                self::assertSame('WEBHOOK_SIGNATURE_INVALID', $e->code);
            }
        }
        self::assertSame('webhook.test', Webhook::verify($body, $sig, secret: $secret, now: $now)->type);
    }
}
