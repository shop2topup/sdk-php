<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit;

use Shop2Topup\Client;
use Shop2Topup\Http\HttpRequest;
use Shop2Topup\Http\HttpResponse;
use Shop2Topup\Http\TransportException;
use Shop2Topup\Tests\Unit\Support\FakeClock;

/** The kept catalogue lists (SDK_CONTRACT.md §10.21): the API allows 2 calls a minute per list. */
final class CatalogCacheTest extends TestCase
{
    private string $dir;
    private FakeClock $clock;
    /** @var list<string> */
    private array $calls = [];
    private HttpResponse|\Throwable|null $down = null;
    private float $price = 0.95;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/s2t-sdk-test-' . bin2hex(random_bytes(6));
        $this->clock = new FakeClock();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            unlink($f);
        }
        if (is_dir($this->dir)) {
            rmdir($this->dir);
        }
    }

    /** @param array<string, mixed> $extra a new client = a new PHP page: nothing in memory */
    private function page(array $extra = [], string $key = self::KEY): Client
    {
        return new Client($key, array_merge([
            'baseUrl' => self::BASE,
            'transport' => $this->answer(...),
            'clock' => [$this->clock, 'clock'],
            'sleep' => [$this->clock, 'sleep'],
            'catalogCacheDir' => $this->dir,
        ], $extra));
    }

    private function answer(HttpRequest $r): HttpResponse
    {
        $this->calls[] = substr($r->url, strlen(self::BASE));
        if ($this->down instanceof \Throwable) {
            throw $this->down;
        }
        return $this->down ?? self::json(200, ['success' => true, 'data' => match (explode('?', end($this->calls))[0]) {
            '/catalog/big-categories' => [['id' => 1, 'name' => 'Mobile', 'image_url' => 'https://img/1.webp'], ['id' => 2, 'name' => 'Cards']],
            '/catalog/categories' => [
                ['id' => 10, 'name' => 'Free Fire', 'big_category_id' => 1, 'big_category_name' => 'Mobile', 'image_url' => 'https://img/10.webp'],
                ['id' => 20, 'name' => 'Steam', 'big_category_id' => 2, 'big_category_name' => 'Cards'],
            ],
            default => [
                ['item_id' => 100, 'name' => '100 Diamonds', 'category_id' => 10, 'price' => $this->price, 'in_stock' => true, 'product_type' => 'topup'],
                ['item_id' => 200, 'name' => 'Steam 10', 'category_id' => 20, 'price' => 10, 'in_stock' => true, 'product_type' => 'voucher'],
            ],
        }]);
    }

    /**
     * @param list<\Shop2Topup\Model\Pack> $packs
     * @return list<int>
     */
    private static function ids(array $packs): array
    {
        return array_map(static fn ($p): int => $p->id, $packs);
    }

    public function testTenSearchesOnTenPagesLoadEachListOnce(): void
    {
        for ($i = 0; $i < 10; $i++) {
            self::assertSame([100], self::ids($this->page()->catalog->find('diamonds')));
        }
        self::assertSame(['/catalog/big-categories?for_ui=true', '/catalog/categories?for_ui=true', '/catalog/subcategories'], $this->calls);
    }

    public function testCategoryAfterCategoryIsOneCall(): void
    {
        self::assertSame([100], self::ids($this->page()->catalog->packs(10)));
        self::assertSame([200], self::ids($this->page()->catalog->packs(20)));
        self::assertSame([], $this->page()->catalog->packs(999));
        self::assertSame('0.950000', $this->page()->catalog->packs()[0]->price);
        self::assertCount(1, $this->calls);
        self::assertNull($this->page()->catalog->categories(gameId: 1)[0]->imageUrl);
        self::assertSame('https://img/10.webp', $this->page()->catalog->categories(gameId: 1, withImages: true)[0]->imageUrl);
        self::assertCount(1, $this->page()->catalog->categories(gameId: 2));
        self::assertCount(2, $this->calls);
    }

    public function testLoadedAgainAfterFiveMinutesNotBefore(): void
    {
        $this->page()->catalog->packs();
        $this->clock->now += 299;
        $this->page()->catalog->packs();
        self::assertCount(1, $this->calls);
        $this->price = 1.5;
        $this->clock->now += 2;
        self::assertSame('1.500000', $this->page()->catalog->packs()[0]->price);
        self::assertCount(2, $this->calls);
    }

    public function testFailedReloadServesTheOldList(): void
    {
        $busy = self::json(429, self::errBody('RATE_LIMIT_EXCEEDED', ['action' => 'RETRY_LATER', 'retryable' => true, 'retry_after' => 45]));
        foreach ([$busy, new TransportException('socket hang up', false), self::json(500, self::errBody('INTERNAL_ERROR'))] as $down) {
            $this->tearDown();
            $this->down = null;
            $this->calls = [];
            $this->page()->catalog->packs();
            $this->down = $down;
            $this->clock->now += 301;
            self::assertCount(2, $this->page()->catalog->packs());
            self::assertCount(2, $this->page()->catalog->packs());
            self::assertCount(2, $this->calls, 'one attempt, then every page is quiet for a minute');
            self::assertSame([], $this->clock->sleeps);
            $this->clock->now += 61;
            $this->page()->catalog->packs();
            self::assertCount(3, $this->calls);
            $this->clock->now += 3600;
            $this->catchErr(fn () => $this->page()->catalog->packs());
            $this->clock->sleeps = [];
        }
    }

    public function testAnotherPageIsLoadingTheOldListIsServedAtOnce(): void
    {
        $this->page()->catalog->packs();
        $this->clock->now += 301;
        $lock = fopen((glob($this->dir . '/*.list') ?: [''])[0] . '.lock', 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_EX));
        self::assertCount(2, $this->page()->catalog->packs());
        self::assertCount(1, $this->calls);
        fclose($lock);
    }

    public function testRefusedKeyIsNotHidden(): void
    {
        $this->page()->catalog->packs();
        $this->down = self::json(401, self::errBody('INVALID_API_KEY'));
        $this->clock->now += 301;
        self::assertTrue($this->catchErr(fn () => $this->page()->catalog->packs())->is('INVALID_API_KEY'));
        self::assertTrue($this->catchErr(fn () => $this->page()->catalog->packs())->is('INVALID_API_KEY'));
    }

    public function testTheFileIsPrivateAndNeverHoldsTheKey(): void
    {
        $this->page()->catalog->find('x');
        $files = glob($this->dir . '/*.list') ?: [];
        self::assertCount(3, $files);
        foreach ($files as $f) {
            self::assertSame(0600, fileperms($f) & 0777);
            self::assertStringNotContainsString(self::KEY_SECRET, $f . file_get_contents($f));
        }
        self::assertSame(0700, fileperms($this->dir) & 0777);
    }

    public function testTwoKeysNeverShareAndABadFileOrFolderIsIgnored(): void
    {
        $this->page()->catalog->packs();
        $this->page([], 'other.key')->catalog->packs();
        self::assertCount(2, $this->calls);
        $this->page([], self::KEY_ID . '.mistyped')->catalog->packs(); // the server must see the wrong secret
        self::assertCount(3, $this->calls);

        foreach (glob($this->dir . '/*.list') ?: [] as $f) {
            file_put_contents($f, substr((string) file_get_contents($f), 0, 80)); // half a file
        }
        self::assertCount(2, $this->page()->catalog->packs());
        self::assertCount(4, $this->calls);

        // A folder that cannot be made: memory only, and no PHP warning.
        $client = $this->page(['catalogCacheDir' => __FILE__ . '/nope']);
        $client->catalog->packs();
        self::assertCount(2, $client->catalog->packs());
        self::assertCount(5, $this->calls);
    }

    public function testOffAsksTheApiEveryTime(): void
    {
        $this->page(['catalogCache' => 0])->catalog->packs(10);
        $this->page(['catalogCache' => 0])->catalog->packs(10);
        self::assertSame(['/catalog/subcategories?categoryId=10', '/catalog/subcategories?categoryId=10'], $this->calls);
        self::assertDirectoryDoesNotExist($this->dir);
        $this->expectException(\InvalidArgumentException::class);
        $this->page(['catalogCache' => -1]);
    }
}
