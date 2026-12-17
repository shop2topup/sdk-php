<?php

declare(strict_types=1);

namespace Shop2Topup;

use Shop2Topup\Http\CurlTransport;
use Shop2Topup\Http\HttpRequest;
use Shop2Topup\Http\HttpResponse;
use Shop2Topup\Http\Psr18Transport;
use Shop2Topup\Internal\CatalogCache;
use Shop2Topup\Internal\Http;
use Shop2Topup\Internal\Uuid;
use Shop2Topup\Resource\AccountResource;
use Shop2Topup\Resource\CatalogResource;
use Shop2Topup\Resource\OrdersResource;
use Shop2Topup\Resource\PlayersResource;
use Shop2Topup\Resource\WebhooksResource;

/**
 * The Shop2Topup Reseller API client. Server-side only: the key spends your wallet.
 *
 *     $s2t = new Shop2Topup\Client(getenv('SHOP2TOPUP_API_KEY'));
 *
 * Options (every duration is in seconds):
 * - baseUrl        default env SHOP2TOPUP_BASE_URL, else https://shop2topup.com/api/endpoints/v1
 * - timeout        per HTTP attempt, default 30
 * - maxRetries     extra attempts after the first, default 2 (3 attempts at most)
 * - maxRetryWait   longest server retry_after the SDK sleeps through on its own, default 30; longer → it throws
 * - webhookSecret  only for $client->webhooks->verify()
 * - catalogCache   seconds catalog->games / categories / packs / find reuse a loaded list; default 300 (5 min);
 *                  0 = ask the API on every call (it allows 2 calls a minute per list). catalog->price is always live
 * - catalogCacheDir folder for those lists (products and your prices, never the key), shared by your PHP pages;
 *                  nobody but your PHP user should be able to write in it.
 *                  Default: a private folder in the system's temp folder
 * - userAgent      appended to the SDK's own User-Agent
 * - transport      a callable(HttpRequest): HttpResponse, or a PSR-18 ClientInterface (then also requestFactory and
 *                  streamFactory, PSR-17). Default: the built-in curl transport.
 * - requestFactory PSR-17 RequestFactoryInterface (with a PSR-18 transport)
 * - streamFactory  PSR-17 StreamFactoryInterface (with a PSR-18 transport)
 * - clock          for tests: callable(): float, epoch seconds. Default microtime(true)
 * - sleep          for tests: callable(float $seconds): void. Default usleep
 */
final class Client implements \JsonSerializable
{
    public const VERSION = '1.1.0';
    public const DEFAULT_BASE_URL = 'https://shop2topup.com/api/endpoints/v1';

    /** `<keyId>.<secret>`: one dot, both parts non-empty, printable ASCII without spaces. */
    private const API_KEY = '/^[\x21-\x2D\x2F-\x7E]+\.[\x21-\x2D\x2F-\x7E]+$/D';

    private const OPTIONS = ['baseUrl', 'timeout', 'maxRetries', 'maxRetryWait', 'catalogCache', 'catalogCacheDir', 'webhookSecret', 'userAgent', 'transport', 'requestFactory', 'streamFactory', 'clock', 'sleep'];

    public readonly AccountResource $account;
    public readonly CatalogResource $catalog;
    public readonly PlayersResource $players;
    public readonly OrdersResource $orders;
    public readonly WebhooksResource $webhooks;
    /** The public half of the key (safe to log). */
    public readonly string $keyId;
    public readonly string $baseUrl;

    /**
     * @param string|false|null    $apiKey  `<keyId>.<secret>` from the reseller panel; null (or getenv()'s false) → env SHOP2TOPUP_API_KEY
     * @param array<string, mixed> $options see the class comment
     *
     * @throws Shop2TopupException       INVALID_API_KEY_FORMAT (before any request)
     * @throws \InvalidArgumentException a bad option
     */
    public function __construct(
        #[\SensitiveParameter] string|false|null $apiKey = null,
        #[\SensitiveParameter] array $options = []
    ) {
        foreach (array_keys($options) as $name) {
            if (!in_array($name, self::OPTIONS, true)) {
                throw new \InvalidArgumentException(sprintf('Shop2Topup: unknown option "%s" (known: %s).', (string) $name, implode(', ', self::OPTIONS)));
            }
        }

        $rawKey = is_string($apiKey) && $apiKey !== '' ? $apiKey : self::env('SHOP2TOPUP_API_KEY');
        $key = $rawKey === null ? '' : trim($rawKey);
        if (preg_match(self::API_KEY, $key) !== 1) {
            throw Shop2TopupException::sdk(
                ErrorCode::INVALID_API_KEY_FORMAT,
                $rawKey === null
                    ? 'No API key: pass it to new Client(...) or set SHOP2TOPUP_API_KEY. It looks like <keyId>.<secret>.'
                    : 'The API key does not look like <keyId>.<secret> (one dot, both parts non-empty, no spaces).'
            );
        }

        $base = $options['baseUrl'] ?? self::env('SHOP2TOPUP_BASE_URL') ?? self::DEFAULT_BASE_URL;
        if (!is_string($base)) {
            throw new \InvalidArgumentException('Shop2Topup: baseUrl must be a string.');
        }
        $base = rtrim(trim($base), '/');
        if (preg_match('#^https?://[^/\s]+#i', $base) !== 1) {
            throw new \InvalidArgumentException('Shop2Topup: baseUrl must be an http(s) URL.');
        }

        $maxRetries = $options['maxRetries'] ?? 2;
        if (!is_int($maxRetries) || $maxRetries < 0) {
            throw new \InvalidArgumentException('Shop2Topup: maxRetries must be an integer ≥ 0.');
        }

        $webhookSecret = $options['webhookSecret'] ?? null;
        if ($webhookSecret !== null && !is_string($webhookSecret)) {
            throw new \InvalidArgumentException('Shop2Topup: webhookSecret must be a string.');
        }
        $userAgent = $options['userAgent'] ?? null;
        if ($userAgent !== null && !is_string($userAgent)) {
            throw new \InvalidArgumentException('Shop2Topup: userAgent must be a string.');
        }

        $clock = $options['clock'] ?? static fn (): float => microtime(true);
        $sleep = $options['sleep'] ?? static function (float $seconds): void {
            usleep((int) round($seconds * 1_000_000));
        };
        if (!is_callable($clock) || !is_callable($sleep)) {
            throw new \InvalidArgumentException('Shop2Topup: clock and sleep must be callables.');
        }

        $http = new Http(
            $key,
            $webhookSecret === '' ? null : $webhookSecret,
            $base,
            self::seconds('timeout', $options['timeout'] ?? null, 30, false),
            $maxRetries,
            self::seconds('maxRetryWait', $options['maxRetryWait'] ?? null, 30, true),
            Http::userAgent($userAgent),
            self::transport($options),
            $clock,
            $sleep
        );

        $catalogCache = self::seconds('catalogCache', $options['catalogCache'] ?? null, 300, true);
        $cacheDir = $options['catalogCacheDir'] ?? null;
        if ($cacheDir !== null && (!is_string($cacheDir) || trim($cacheDir) === '')) {
            throw new \InvalidArgumentException('Shop2Topup: catalogCacheDir must be a folder path.');
        }

        $this->keyId = substr($key, 0, (int) strpos($key, '.'));
        $this->baseUrl = $base;
        $this->account = new AccountResource($http);
        $this->catalog = new CatalogResource($http, $catalogCache > 0 ? new CatalogCache($http, $catalogCache, $cacheDir) : null);
        $this->players = new PlayersResource($http);
        $this->orders = new OrdersResource($http);
        $this->webhooks = new WebhooksResource($http);
    }

    /** A new random order id (UUID v4). Save it in your database, then pass it to orders->buy(). */
    public static function newOrderId(): string
    {
        return Uuid::v4();
    }

    /** Masked: Shop2Topup\Client(keyId=…, apiKey=…****). The key never appears. */
    public function __toString(): string
    {
        return sprintf('Shop2Topup\Client(keyId=%s, apiKey=%s.****, baseUrl=%s)', $this->keyId, $this->keyId, $this->baseUrl);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    /** @return array<string, string> */
    public function jsonSerialize(): array
    {
        return ['keyId' => $this->keyId, 'apiKey' => $this->keyId . '.****', 'baseUrl' => $this->baseUrl];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('Shop2Topup: the client cannot be serialized (it would carry the key); build a new one from your configuration.');
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('Shop2Topup: the client cannot be unserialized.');
    }

    private static function env(string $name): ?string
    {
        $v = getenv($name);
        if (is_string($v) && $v !== '') {
            return $v;
        }
        foreach ([$_ENV, $_SERVER] as $source) {
            if (isset($source[$name]) && is_string($source[$name]) && $source[$name] !== '') {
                return $source[$name];
            }
        }
        return null;
    }

    private static function seconds(string $name, mixed $v, float $default, bool $allowZero): float
    {
        if ($v === null) {
            return $default;
        }
        if ((!is_int($v) && !is_float($v)) || !is_finite((float) $v) || $v < 0 || (!$allowZero && $v == 0)) {
            throw new \InvalidArgumentException(sprintf('Shop2Topup: %s must be a %s number of seconds.', $name, $allowZero ? 'non-negative' : 'positive'));
        }
        return (float) $v;
    }

    /**
     * @param array<string, mixed> $options
     * @return callable(HttpRequest): HttpResponse
     */
    private static function transport(array $options): callable
    {
        $t = $options['transport'] ?? null;
        if ($t === null) {
            return new CurlTransport();
        }
        if ($t instanceof \Psr\Http\Client\ClientInterface) {
            $requestFactory = $options['requestFactory'] ?? ($t instanceof \Psr\Http\Message\RequestFactoryInterface ? $t : null);
            $streamFactory = $options['streamFactory'] ?? ($t instanceof \Psr\Http\Message\StreamFactoryInterface ? $t : null);
            if (!is_object($requestFactory) || !is_object($streamFactory)) {
                throw new \InvalidArgumentException('Shop2Topup: a PSR-18 transport needs the requestFactory and streamFactory options (PSR-17).');
            }
            return new Psr18Transport($t, $requestFactory, $streamFactory);
        }
        if (is_callable($t)) {
            return $t;
        }
        throw new \InvalidArgumentException('Shop2Topup: transport must be a callable(HttpRequest): HttpResponse or a PSR-18 ClientInterface.');
    }
}
