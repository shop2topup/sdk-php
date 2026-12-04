<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit;

use Shop2Topup\Http\HttpRequest;
use Shop2Topup\Http\HttpResponse;
use Shop2Topup\Tests\Unit\Support\FakeTransport;

/** Second money review (2026-12-02), rulings 1, 6 and 7 for PHP. */
final class ReviewFixes3Test extends TestCase
{
    private const MY_ID = '01912345-6789-7abc-8def-0123456789ab';
    /** A configured webhook secret (>= 4 characters) that also occurs inside the order UUID. */
    private const SECRET_IN_ID = '7abc-8def';

    /** Ruling 1: fails if redaction runs on the body before parsing (the returned id would contain ****). */
    public function testSecretInsideCreatedOrderUuidAndFieldsIsKept(): void
    {
        $t = new FakeTransport(static function (HttpRequest $r): HttpResponse {
            $id = json_decode((string) $r->body, true)['order_id'];
            return self::json(201, ['success' => true, 'data' => ['success' => true, 'data' => self::orderRaw([
                'order_id' => $id, 'player_name' => 'P-' . self::SECRET_IN_ID, 'subcategory_name' => 'Pack ' . self::SECRET_IN_ID,
            ])]]);
        });
        [$client] = self::makeClient($t, null, ['webhookSecret' => self::SECRET_IN_ID]);
        $order = $client->orders->buy(packId: 9, expectedPrice: '1.000000', orderId: self::MY_ID);
        self::assertSame(self::MY_ID, $order->id);
        self::assertSame('P-' . self::SECRET_IN_ID, $order->playerName);
        self::assertSame('Pack ' . self::SECRET_IN_ID, $order->raw['subcategory_name']);
        self::assertCount(1, $t->calls);
    }

    public function testGetAndAccountKeepSecretLookingSubstrings(): void
    {
        $t = new FakeTransport(
            self::json(200, ['success' => true, 'data' => self::orderRaw(['order_id' => self::MY_ID])]),
            self::json(200, ['success' => true, 'account' => ['email' => self::SECRET_IN_ID . '@b.c', 'wallet' => '1.000000']])
        );
        [$client] = self::makeClient($t, null, ['webhookSecret' => self::SECRET_IN_ID]);
        self::assertSame(self::MY_ID, $client->orders->get(self::MY_ID)->id);
        self::assertSame(self::SECRET_IN_ID . '@b.c', $client->account->get()->email);
    }

    /** Ruling 1: an error body echoing the secret is still masked everywhere in the exception. */
    public function testErrorBodyEchoingTheSecretIsStillMasked(): void
    {
        $t = new FakeTransport(
            self::json(400, self::errBody('INVALID_PARAMETER_FORMAT', [
                'message' => 'bad ' . self::SECRET_IN_ID,
                'details' => ['field' => 'f-' . self::SECRET_IN_ID, 'list' => [self::SECRET_IN_ID], 'n' => 1.25],
            ])),
            self::json(200, ['success' => true, 'account' => ['email' => self::SECRET_IN_ID . '@b.c']])
        );
        [$client] = self::makeClient($t, null, ['maxRetries' => 0, 'webhookSecret' => self::SECRET_IN_ID]);
        $e1 = $this->catchErr(fn () => $client->account->get());
        self::assertSame('INVALID_PARAMETER_FORMAT', $e1->code);
        self::assertSame('bad ****', $e1->getMessage());
        self::assertSame('1.25', $e1->details['n'], 'numbers stay exact strings');
        $e2 = $this->catchErr(fn () => $client->account->get());
        self::assertSame('UNEXPECTED_RESPONSE', $e2->code);
        foreach ([$e1, $e2] as $err) {
            $dumps = [$err->getMessage(), (string) $err, (string) json_encode($err), print_r($err, true), var_export($err->raw, true), var_export($err->details, true)];
            foreach ($dumps as $d) {
                self::assertStringNotContainsString(self::SECRET_IN_ID, $d, $err->code);
            }
        }
    }

    /** Ruling 6: fails if a JsonException escapes buy() after the order id is assigned (no id on the error). */
    public function testBodyEncodingFailureIsLocalInvalidParameterFormatWithTheId(): void
    {
        $t = new FakeTransport();
        [$client] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->orders->buy(packId: 9, expectedPrice: '1.000000', fields: ['player_id' => "\xB1\x31legacy"]));
        self::assertSame('INVALID_PARAMETER_FORMAT', $err->code);
        self::assertSame(0, $err->status);
        self::assertFalse($err->orderMayExist());
        self::assertIsString($err->orderId);
        self::assertMatchesRegularExpression(self::UUID_V4, (string) $err->orderId);
        self::assertSame([], $t->calls, 'nothing sent');

        $err2 = $this->catchErr(fn () => $client->orders->buy(packId: 9, expectedPrice: '1.000000', fields: ['player_id' => "\xB1"], orderId: self::MY_ID));
        self::assertSame('INVALID_PARAMETER_FORMAT', $err2->code);
        self::assertSame(self::MY_ID, $err2->orderId);
    }

    /** Ruling 7: fails if a whole max_quantity written with an exponent (5e0) gives a null availableQuantity. */
    public function testAvailableQuantityReadsIntegralExponentForms(): void
    {
        $cases = ['5e0' => 5, '5.0' => 5, '50E-1' => 5, '0.5e1' => 5, '1e3' => 1000, '5' => 5, '5.5' => null, '5e-1' => null, '"7"' => 7, '"abc"' => null];
        foreach ($cases as $wire => $want) {
            $t = new FakeTransport(self::rawJson(400, '{"success":false,"error":{"code":"INSUFFICIENT_STOCK","message":"m","action":"FIX_INPUT","retryable":false,"retry_after":null,"details":{"max_quantity":' . $wire . '}}}'));
            [$client] = self::makeClient($t);
            $err = $this->catchErr(fn () => $client->orders->buy(packId: 9, expectedPrice: '1.000000', orderId: self::MY_ID));
            self::assertSame('INSUFFICIENT_STOCK', $err->code);
            self::assertSame($want, $err->availableQuantity, 'max_quantity ' . $wire);
            self::assertSame($want, $err->getAvailableQuantity(), 'max_quantity ' . $wire);
        }
    }
}
