<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit;

use Shop2Topup\Http\HttpRequest;
use Shop2Topup\Http\HttpResponse;
use Shop2Topup\Tests\Unit\Support\FakeTransport;

final class CatalogTest extends TestCase
{
    public function testAccountGetPayloadUnderAccountBalanceStaysAString(): void
    {
        $t = new FakeTransport(self::json(200, ['success' => true, 'account' => ['email' => 'partner@example.com', 'wallet' => '1250.500000']]));
        [$client] = self::makeClient($t);
        $acc = $client->account->get();
        self::assertSame('partner@example.com', $acc->email);
        self::assertSame('1250.500000', $acc->balance);
        self::assertSame('1250.500000', $acc->raw['wallet']);
        self::assertSame('/account', $t->path(0));
    }

    public function testAccountGetWithDataEnvelopeIsUnexpectedResponseNotRetried(): void
    {
        $t = new FakeTransport(self::json(200, ['success' => true, 'data' => ['email' => 'x', 'wallet' => '1.000000']]));
        [$client] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->account->get());
        self::assertSame('UNEXPECTED_RESPONSE', $err->code);
        self::assertSame('RETRY_LATER', $err->action);
        self::assertTrue($err->retryable);
        self::assertSame(200, $err->status);
        self::assertLessThanOrEqual(500, strlen($err->details['body']));
        self::assertCount(1, $t->calls);
    }

    public function testGamesAndCategoriesQueryParamsAndMapping(): void
    {
        $t = new FakeTransport(
            self::json(200, ['success' => true, 'data' => [['id' => 1, 'name' => 'Mobile Games', 'description' => 'd', 'image_url' => 'https://img/1.webp']]]),
            self::json(200, ['success' => true, 'data' => [
                ['id' => 12, 'name' => 'Free Fire', 'description' => null, 'big_category_id' => 1, 'big_category_name' => 'Mobile Games', 'region_note' => 'Players from Thailand only.'],
                ['id' => 13, 'name' => 'Free Fire SG', 'description' => null, 'big_category_id' => 1, 'big_category_name' => 'Mobile Games'],
            ]]),
            self::json(200, ['success' => true, 'data' => []])
        );
        [$client] = self::makeClient($t);
        $games = $client->catalog->games(locale: 'fr', withImages: true);
        self::assertSame([1, 'Mobile Games', 'd', 'https://img/1.webp'], [$games[0]->id, $games[0]->name, $games[0]->description, $games[0]->imageUrl]);
        $cats = $client->catalog->categories(gameId: 1);
        self::assertSame(1, $cats[0]->gameId);
        self::assertSame('Mobile Games', $cats[0]->gameName);
        self::assertNull($cats[0]->imageUrl);
        self::assertSame('Players from Thailand only.', $cats[0]->regionNote);
        self::assertNull($cats[1]->regionNote, 'no region_note on the wire: null');
        self::assertSame([], $client->catalog->games());
        self::assertSame(self::BASE . '/catalog/big-categories?locale=fr&for_ui=true', $t->calls[0]->url);
        self::assertSame(self::BASE . '/catalog/categories?bigCategoryId=1', $t->calls[1]->url);
        self::assertSame(self::BASE . '/catalog/big-categories', $t->calls[2]->url);
    }

    public function testPacksListPriceNumberToSixDecimalStringAndMapping(): void
    {
        $t = new FakeTransport(self::rawJson(200, '{"success":true,"data":['
            . '{"id":999,"item_id":999,"name":"FF 100 Diamonds","description":"100","category_id":12,"category_name":"Free Fire","price":0.95,"in_stock":true,"product_type":"topup","fulfillment_type":"api","returns_voucher":false,"conditions":{}},'
            . '{"item_id":1001,"name":"Steam 10","category_id":30,"price":10,"in_stock":false,"product_type":"voucher"},'
            . '{"item_id":1002,"name":"Big","category_id":30,"price":1234.5,"in_stock":true,"product_type":"voucher"}'
            . ']}'));
        [$client] = self::makeClient($t);
        $packs = $client->catalog->packs(categoryId: 12);
        self::assertSame(self::BASE . '/catalog/subcategories?categoryId=12', $t->calls[0]->url);
        self::assertSame(999, $packs[0]->id);
        self::assertSame('0.950000', $packs[0]->price);
        self::assertSame('topup', $packs[0]->type);
        self::assertTrue($packs[0]->inStock);
        self::assertSame(12, $packs[0]->categoryId);
        self::assertSame('Free Fire', $packs[0]->categoryName);
        self::assertFalse($packs[0]->pricesLocked);
        self::assertFalse(property_exists($packs[0], 'fulfillmentType'));
        self::assertSame('api', $packs[0]->raw['fulfillment_type']);
        self::assertSame('0.95', $packs[0]->raw['price'], 'raw keeps the server number as its exact text');
        self::assertSame('10.000000', $packs[1]->price);
        self::assertSame('voucher', $packs[1]->type);
        self::assertFalse($packs[1]->inStock);
        self::assertSame('1234.500000', $packs[2]->price);
    }

    /**
     * Money from the JSON text, never through a float: values a float cannot hold, more than six decimals,
     * exponents, and the deep sum 0.1 + 0.2.
     */
    public function testPacksListPricesAreExactDecimalStrings(): void
    {
        $prices = [
            '0.1' => '0.100000',
            '1234.56789' => '1234.567890',
            '0.000001' => '0.000001',
            '1e-6' => '0.000001',
            '2.5E3' => '2500.000000',
            '0.3' => '0.300000',
            '9007199254740993.000001' => '9007199254740993.000001',
            '0.1234565' => '0.123457',
            '0.9999995' => '1.000000',
            '12' => '12.000000',
            '0' => '0.000000',
        ];
        $items = [];
        $i = 1;
        foreach (array_keys($prices) as $literal) {
            $items[] = '{"item_id":' . $i++ . ',"name":"p","category_id":1,"price":' . $literal . ',"in_stock":true,"product_type":"topup"}';
        }
        $t = new FakeTransport(self::rawJson(200, '{"success":true,"data":[' . implode(',', $items) . ']}'));
        [$client] = self::makeClient($t);
        $got = [];
        foreach ($client->catalog->packs() as $p) {
            self::assertIsString($p->price);
            $got[] = $p->price;
        }
        self::assertSame(array_values($prices), $got);
    }

    public function testPacksPricesLockedPriceNullAndPricesLockedTrue(): void
    {
        $t = new FakeTransport(self::json(200, [
            'success' => true,
            'prices_locked' => true,
            'data' => [
                ['item_id' => 999, 'name' => 'FF 100', 'category_id' => 12, 'in_stock' => true, 'product_type' => 'topup'],
                ['item_id' => 1000, 'name' => 'FF 200', 'category_id' => 12, 'price' => null, 'in_stock' => false, 'product_type' => 'topup'],
            ],
        ]));
        [$client] = self::makeClient($t);
        $packs = $client->catalog->packs(categoryId: 12);
        foreach ($packs as $p) {
            self::assertNull($p->price);
            self::assertTrue($p->pricesLocked);
        }
        self::assertTrue($packs[0]->inStock);
    }

    public function testPriceExactStringsDiscountNumberFormattedReloadRequired(): void
    {
        $t = new FakeTransport(
            self::rawJson(200, '{"success":true,"data":{"item_id":999,"item_name":"FF 100 Diamonds","unit_price":"0.950000","currency":"USD","original_price":"0.990000","discount_applied":0.04,"pricing_level_id":null,"in_stock":true,"timestamp":"2024-06-15T12:00:00Z"}}'),
            self::json(403, self::errBody('RELOAD_REQUIRED', ['action' => 'TOP_UP', 'message' => 'Reload your account to see prices.']))
        );
        [$client] = self::makeClient($t);
        $price = $client->catalog->price(999);
        self::assertSame(self::BASE . '/catalog/subcategory/999/price', $t->calls[0]->url);
        self::assertSame(999, $price->packId);
        self::assertSame('FF 100 Diamonds', $price->packName);
        self::assertSame('0.950000', $price->price);
        self::assertSame('0.990000', $price->listPrice);
        self::assertSame('0.040000', $price->discount);
        self::assertTrue($price->inStock);
        self::assertNotNull($price->at);
        self::assertSame('2024-06-15T12:00:00+00:00', $price->at->format(DATE_ATOM));
        self::assertSame('UTC', $price->at->getTimezone()->getName());
        $err = $this->catchErr(fn () => $client->catalog->price(999));
        self::assertSame('RELOAD_REQUIRED', $err->code);
        self::assertSame('TOP_UP', $err->action);
        self::assertSame(403, $err->status);
        self::assertCount(2, $t->calls);
    }

    public function testFieldsNameTypePlaceholderOptions(): void
    {
        $t = new FakeTransport(self::json(200, ['success' => true, 'data' => [
            ['field_name' => 'player_id', 'data_type' => 'text', 'placeholder' => 'Enter player ID'],
            ['field_name' => 'server', 'data_type' => 'single_select', 'placeholder' => 'Select server', 'select_options' => ['Asia', 'Europe']],
        ]]));
        [$client] = self::makeClient($t);
        $fields = $client->catalog->fields(12);
        self::assertSame(self::BASE . '/catalog/category/12/requirements', $t->calls[0]->url);
        self::assertSame(
            [['player_id', 'text', 'Enter player ID', []], ['server', 'single_select', 'Select server', ['Asia', 'Europe']]],
            array_map(fn ($f) => [$f->name, $f->type, $f->placeholder, $f->options], $fields)
        );
    }

    public function testFieldsNoRequirementsFoundIsAnEmptyListOtherErrorsStillThrow(): void
    {
        $t = new FakeTransport(
            self::json(404, self::errBody('NO_REQUIREMENTS_FOUND', ['action' => 'NONE', 'retryable' => false, 'message' => 'This category needs no input'])),
            self::json(404, self::errBody('NO_REQUIREMENTS_FOUND', ['action' => 'NONE', 'retryable' => true, 'retry_after' => null])),
            self::json(400, self::errBody('INVALID_CATEGORY_ID'))
        );
        [$client, $clock] = self::makeClient($t);
        self::assertSame([], $client->catalog->fields(10467));
        self::assertSame([], $client->catalog->fields(10467));
        $err = $this->catchErr(fn () => $client->catalog->fields(0));
        self::assertSame('INVALID_CATEGORY_ID', $err->code);
        self::assertCount(3, $t->calls, 'NO_REQUIREMENTS_FOUND is not retried');
        self::assertSame([], $clock->sleeps);

        $t2 = new FakeTransport(self::json(404, self::errBody('NO_REQUIREMENTS_FOUND', ['action' => 'NONE'])));
        [$c2] = self::makeClient($t2);
        $other = $this->catchErr(fn () => $c2->catalog->price(1));
        self::assertSame('NO_REQUIREMENTS_FOUND', $other->code, 'only fields() turns this code into []');
        self::assertSame('NONE', $other->action, 'the server action wins over the catalog RETRY_LATER');
    }

    public function testFindCaseAndAccentInsensitiveOnPackCategoryGameNamesWithTypeFilter(): void
    {
        $route = static function (HttpRequest $req): HttpResponse {
            $path = (string) preg_replace('#^.*/endpoints/v1#', '', (string) parse_url($req->url, PHP_URL_PATH));
            if ($path === '/catalog/big-categories') {
                return self::json(200, ['success' => true, 'data' => [['id' => 1, 'name' => 'SDK Bench Game'], ['id' => 2, 'name' => 'Other']]]);
            }
            if ($path === '/catalog/categories') {
                return self::json(200, ['success' => true, 'data' => [
                    ['id' => 10, 'name' => 'Bench Top-ups', 'big_category_id' => 1],
                    ['id' => 11, 'name' => 'Bench Cards', 'big_category_id' => 1],
                    ['id' => 20, 'name' => 'Pokémon Cards', 'big_category_id' => 2],
                ]]);
            }
            if ($path === '/catalog/subcategories') {
                return self::json(200, ['success' => true, 'data' => [
                    ['item_id' => 1, 'name' => 'T OK', 'category_id' => 10, 'price' => 1, 'in_stock' => true, 'product_type' => 'topup'],
                    ['item_id' => 2, 'name' => 'G OK', 'category_id' => 11, 'price' => 2, 'in_stock' => true, 'product_type' => 'voucher'],
                    ['item_id' => 3, 'name' => 'Pokemon 10', 'category_id' => 20, 'price' => 3, 'in_stock' => true, 'product_type' => 'voucher'],
                    ['item_id' => 4, 'name' => 'Café Crème', 'category_id' => 20, 'price' => 4, 'in_stock' => true, 'product_type' => 'voucher'],
                ]]);
            }
            throw new \LogicException('unexpected ' . $path);
        };
        $t = new FakeTransport(...array_fill(0, 9, $route));
        [$client] = self::makeClient($t);
        $ids = static fn (array $packs): array => array_map(static fn ($p) => $p->id, $packs);
        self::assertSame([1, 2], $ids($client->catalog->find('sdk BENCH')));
        self::assertSame([3, 4], $ids($client->catalog->find('pokemon')));
        self::assertSame([4], $ids($client->catalog->find('cafe creme', type: 'voucher')));
        self::assertCount(9, $t->calls);
    }

    public function testPlayersCheckBodyHasSubCategoryIdPlayerIdAndExtraFieldsAsStrings(): void
    {
        $t = new FakeTransport(self::json(200, ['success' => true, 'data' => ['player_id' => '123456789', 'player_name' => 'ProGamer99', 'region' => 'Asia', 'zone_id' => 'os_asia']]));
        [$client] = self::makeClient($t);
        $p = $client->players->check(packId: 1024, playerId: 123456789, fields: ['zone_id' => 'os_asia', 'level' => 5]);
        self::assertSame(['zone_id' => 'os_asia', 'level' => '5', 'sub_category_id' => 1024, 'player_id' => '123456789'], $t->json(0));
        self::assertSame('/player/validate', $t->path(0));
        self::assertSame([true, '123456789', 'ProGamer99', 'Asia', 'os_asia'], [$p->needed, $p->playerId, $p->playerName, $p->region, $p->zoneId]);
    }

    public function testPlayersCheckNoValidationRequiredIsNeededFalse(): void
    {
        $t = new FakeTransport(self::json(200, ['success' => true, 'data' => ['validated' => false, 'reason' => 'NO_PLAYER_VALIDATION_REQUIRED']]));
        [$client] = self::makeClient($t);
        $p = $client->players->check(packId: 1, playerId: 'x');
        self::assertSame([false, null, null, null, null], [$p->needed, $p->playerId, $p->playerName, $p->region, $p->zoneId]);
    }
}
