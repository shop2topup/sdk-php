<?php

declare(strict_types=1);

namespace Shop2Topup\Resource;

use Shop2Topup\ErrorCode;
use Shop2Topup\Internal\CatalogCache;
use Shop2Topup\Internal\Http;
use Shop2Topup\Internal\Json;
use Shop2Topup\Internal\Read;
use Shop2Topup\Internal\Text;
use Shop2Topup\Model\Category;
use Shop2Topup\Model\Field;
use Shop2Topup\Model\Game;
use Shop2Topup\Model\Pack;
use Shop2Topup\Model\PackPrice;
use Shop2Topup\Shop2TopupException;

/**
 * $client->catalog: games → categories → packs, prices, per-category fields.
 *
 * The API allows 2 calls a minute for each of the three lists. So games, categories, packs and find load a whole
 * list once, keep it for `catalogCache` seconds (default 5 minutes) and filter it on your side. price and fields are
 * always live (600 calls a minute, shared by the two).
 */
final class CatalogResource
{
    /** @internal */
    public function __construct(private readonly Http $http, private readonly ?CatalogCache $cache = null)
    {
    }

    /**
     * The rows of one whole list, from the kept copy.
     *
     * @param array<string, scalar|null> $query
     * @return array{rows: list<array<string, mixed>>, locked: bool}
     */
    private function whole(CatalogCache $cache, string $path, array $query = []): array
    {
        $res = $cache->get($path, $query, $this->dataList(...));
        return ['rows' => $this->dataList($res), 'locked' => ($res['body']['prices_locked'] ?? null) === true];
    }

    /** An id the server refuses (zero, negative, over nine digits) is sent to it, so its error stays the same. */
    private static function canFilter(?int $id): bool
    {
        return $id === null || ($id > 0 && $id <= 999_999_999);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>> the rows of one parent; without image_url unless asked for
     */
    private static function pick(array $rows, string $field, ?int $id, bool $withImages): array
    {
        $out = [];
        foreach ($rows as $row) {
            if ($id !== null && ($row[$field] ?? null) !== $id) {
                continue;
            }
            if (!$withImages) {
                unset($row['image_url']);
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Every game (API: big category).
     *
     * @param string|null $locale     language of `description` (en, fr, es, ru, ar, tr, fa...)
     * @param bool        $withImages include imageUrl
     *
     * @return list<Game>
     * @throws Shop2TopupException
     */
    public function games(?string $locale = null, bool $withImages = false): array
    {
        if ($this->cache !== null) {
            $rows = $this->whole($this->cache, '/catalog/big-categories', ['locale' => $locale, 'for_ui' => 'true'])['rows'];
            return array_map([Game::class, 'fromApi'], self::pick($rows, 'id', null, $withImages));
        }
        $res = $this->http->request('GET', '/catalog/big-categories', ['locale' => $locale, 'for_ui' => $withImages ? 'true' : null]);
        return array_map([Game::class, 'fromApi'], $this->dataList($res));
    }

    /**
     * Categories, optionally of one game. $locale has no effect on categories today (sent as given); $withImages
     * includes imageUrl.
     *
     * @return list<Category>
     * @throws Shop2TopupException
     */
    public function categories(?int $gameId = null, ?string $locale = null, bool $withImages = false): array
    {
        if ($this->cache !== null && self::canFilter($gameId)) {
            $rows = $this->whole($this->cache, '/catalog/categories', ['for_ui' => 'true'])['rows'];
            return array_map([Category::class, 'fromApi'], self::pick($rows, 'big_category_id', $gameId, $withImages));
        }
        $res = $this->http->request('GET', '/catalog/categories', ['bigCategoryId' => $gameId, 'locale' => $locale, 'for_ui' => $withImages ? 'true' : null]);
        return array_map([Category::class, 'fromApi'], $this->dataList($res));
    }

    /**
     * Packs, optionally of one category. `price` is the list price formatted to six decimals (null when pricesLocked);
     * catalog->price($packId)->price is the exact one to show and to pass as expectedPrice. $locale and $withImages
     * have no effect on packs today (sent as given).
     *
     * @return list<Pack>
     * @throws Shop2TopupException
     */
    public function packs(?int $categoryId = null, ?string $locale = null, bool $withImages = false): array
    {
        if ($this->cache !== null && self::canFilter($categoryId)) {
            $kept = $this->whole($this->cache, '/catalog/subcategories');
            return array_map(static fn (array $row): Pack => Pack::fromApi($row, $kept['locked']), self::pick($kept['rows'], 'category_id', $categoryId, true));
        }
        $res = $this->http->request('GET', '/catalog/subcategories', ['categoryId' => $categoryId, 'locale' => $locale, 'for_ui' => $withImages ? 'true' : null]);
        $locked = ($res['body']['prices_locked'] ?? null) === true;
        $out = [];
        foreach ($this->dataList($res) as $raw) {
            $out[] = Pack::fromApi($raw, $locked);
        }
        return $out;
    }

    /**
     * The exact price of one pack for your account. Throws RELOAD_REQUIRED (action TOP_UP) when prices are locked.
     *
     * @throws Shop2TopupException
     */
    public function price(int $packId): PackPrice
    {
        $res = $this->http->request('GET', '/catalog/subcategory/' . rawurlencode((string) $packId) . '/price');
        $data = $res['body']['data'] ?? null;
        $price = Json::isRecord($data) ? PackPrice::fromApi($data) : null;
        if ($price === null) {
            throw $this->http->shapeError($res['text'], 'no `data.unit_price`');
        }
        return $price;
    }

    /**
     * The inputs a category needs (player id, zone, server...). Build your form from them.
     * An empty array means the category needs no input (every gift-card category): buy with fields: [].
     *
     * @return list<Field>
     * @throws Shop2TopupException
     */
    public function fields(int $categoryId): array
    {
        try {
            $res = $this->http->request('GET', '/catalog/category/' . rawurlencode((string) $categoryId) . '/requirements');
        } catch (Shop2TopupException $e) {
            // §10.16: the server answers 404 NO_REQUIREMENTS_FOUND (action NONE) when a category needs no input.
            if ($e->is(ErrorCode::NO_REQUIREMENTS_FOUND)) {
                return [];
            }
            throw $e;
        }
        return array_map([Field::class, 'fromApi'], $this->dataList($res));
    }

    /**
     * Packs whose own name, category name or game name contains $text (case- and accent-insensitive).
     * Searches the kept lists: no API call while they are fresh.
     *
     * @param string|null $type only 'topup' or only 'voucher' packs
     *
     * @return list<Pack>
     * @throws Shop2TopupException
     */
    public function find(string $text, ?string $type = null): array
    {
        $needle = Text::fold($text);
        $games = $this->games();
        $categories = $this->categories();
        $packs = $this->packs();

        $gameName = [];
        foreach ($games as $g) {
            $gameName[$g->id] = $g->name;
        }
        $categoryTexts = [];
        foreach ($categories as $c) {
            $categoryTexts[$c->id] = [$c->name, $c->gameName ?? ($gameName[$c->gameId] ?? '')];
        }

        $out = [];
        foreach ($packs as $p) {
            if ($type !== null && $p->type !== $type) {
                continue;
            }
            if ($needle === '') {
                $out[] = $p;
                continue;
            }
            $hay = array_merge([$p->name, $p->categoryName ?? ''], $categoryTexts[$p->categoryId] ?? []);
            foreach ($hay as $part) {
                if ($part !== '' && str_contains(Text::fold($part), $needle)) {
                    $out[] = $p;
                    break;
                }
            }
        }
        return $out;
    }

    /**
     * @param array{body: array<string, mixed>, text: string, status: int} $res
     * @return list<array<string, mixed>>
     */
    private function dataList(array $res): array
    {
        $data = $res['body']['data'] ?? null;
        if (!Json::isList($data)) {
            throw $this->http->shapeError($res['text'], 'no `data` array');
        }
        return Read::records($data);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return [];
    }
}
