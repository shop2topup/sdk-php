<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit;

use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Shop2Topup\Client;
use Shop2Topup\ErrorCode;
use Shop2Topup\Http\TransportException;
use Shop2Topup\Shop2TopupException;
use Shop2Topup\Tests\Unit\Support\FakeTransport;

final class ClientTest extends TestCase
{
    private string|false $oldKey = false;
    private string|false $oldBase = false;

    protected function setUp(): void
    {
        $this->oldKey = getenv('SHOP2TOPUP_API_KEY');
        $this->oldBase = getenv('SHOP2TOPUP_BASE_URL');
        putenv('SHOP2TOPUP_API_KEY');
        putenv('SHOP2TOPUP_BASE_URL');
        unset($_ENV['SHOP2TOPUP_API_KEY'], $_SERVER['SHOP2TOPUP_API_KEY'], $_ENV['SHOP2TOPUP_BASE_URL'], $_SERVER['SHOP2TOPUP_BASE_URL']);
    }

    protected function tearDown(): void
    {
        putenv($this->oldKey === false ? 'SHOP2TOPUP_API_KEY' : 'SHOP2TOPUP_API_KEY=' . $this->oldKey);
        putenv($this->oldBase === false ? 'SHOP2TOPUP_BASE_URL' : 'SHOP2TOPUP_BASE_URL=' . $this->oldBase);
    }

    public function testConstructorRefusesBadKeysBeforeAnyRequest(): void
    {
        $t = new FakeTransport();
        foreach (['not-a-key', 'a.b.c', '.secret', 'keyid.', 'key id.secret', '', "kid.sec\x01ret", null, false] as $bad) {
            $err = $this->catchErr(fn () => new Client($bad, ['transport' => $t]));
            self::assertSame('INVALID_API_KEY_FORMAT', $err->code, var_export($bad, true));
            self::assertSame('FIX_INPUT', $err->action);
            self::assertFalse($err->retryable);
            self::assertSame(0, $err->status);
            if (is_string($bad) && strlen($bad) > 3) {
                self::assertStringNotContainsString($bad, $err->getMessage(), 'message does not echo the key');
                self::assertStringNotContainsString($bad, (string) $err, '__toString does not echo the key');
            }
        }
        self::assertCount(0, $t->calls);
        self::assertSame('kid', (new Client('  kid.secret  ', ['transport' => $t]))->keyId, 'the key is trimmed');
    }

    public function testApiKeyAndBaseUrlFromEnvTrailingSlashTrimmedDefaultBaseUrl(): void
    {
        putenv('SHOP2TOPUP_API_KEY=' . self::KEY);
        $a = new Client(null, ['transport' => new FakeTransport()]);
        self::assertSame(self::KEY_ID, $a->keyId);
        self::assertSame(Client::DEFAULT_BASE_URL, $a->baseUrl);
        self::assertSame('https://shop2topup.com/api/endpoints/v1', Client::DEFAULT_BASE_URL);
        self::assertSame(self::KEY_ID, (new Client(false, ['transport' => new FakeTransport()]))->keyId, "getenv()'s false falls back to the env");
        putenv('SHOP2TOPUP_BASE_URL=http://127.0.0.1:5402/endpoints/v1///');
        self::assertSame('http://127.0.0.1:5402/endpoints/v1', (new Client(null, ['transport' => new FakeTransport()]))->baseUrl);
        self::assertSame('https://x.test/v1', (new Client(self::KEY, ['baseUrl' => 'https://x.test/v1/', 'transport' => new FakeTransport()]))->baseUrl);
    }

    public function testBadOptionsAreInvalidArgumentException(): void
    {
        $bad = [
            ['base_url' => 'https://x.test'],
            ['baseUrl' => 'ftp://x.test'],
            ['timeout' => 0],
            ['timeout' => '30'],
            ['maxRetries' => -1],
            ['maxRetryWait' => -5],
            ['transport' => 'not callable at all'],
            ['webhookSecret' => 123],
        ];
        foreach ($bad as $options) {
            try {
                new Client(self::KEY, $options);
                self::fail('accepted ' . json_encode($options));
            } catch (\InvalidArgumentException $e) {
                self::assertStringStartsWith('Shop2Topup:', $e->getMessage());
            }
        }
    }

    public function testHeadersOnEveryRequestContentTypeOnlyOnPost(): void
    {
        $t = new FakeTransport(
            self::json(200, ['success' => true, 'account' => ['email' => 'a@b.c', 'wallet' => '1.000000']]),
            self::json(200, ['success' => true, 'data' => ['player_id' => '1', 'player_name' => 'P']])
        );
        [$client] = self::makeClient($t, null, ['userAgent' => 'my-shop/2.1']);
        $client->account->get();
        $client->players->check(packId: 1, playerId: '1');
        [$get, $post] = $t->calls;
        self::assertSame('GET', $get->method);
        self::assertSame(self::BASE . '/account', $get->url);
        self::assertSame('Bearer ' . self::KEY, $get->headers['Authorization']);
        self::assertSame('application/json', $get->headers['Accept']);
        self::assertMatchesRegularExpression('#^shop2topup-php/1\.0\.0 \(php/\d+\.\d+\.\d+[^)]*\) my-shop/2\.1$#', $get->headers['User-Agent']);
        self::assertArrayNotHasKey('Content-Type', $get->headers);
        self::assertNull($get->body);
        self::assertSame(30.0, $get->timeout);
        self::assertSame('POST', $post->method);
        self::assertSame('application/json', $post->headers['Content-Type']);
        self::assertSame('Bearer ' . self::KEY, $post->headers['Authorization']);
    }

    public function testARedirectIsNotFollowed(): void
    {
        $t = new FakeTransport(self::text(302, '', ['Location' => 'https://evil.test/']));
        [$client] = self::makeClient($t);
        $err = $this->catchErr(fn () => $client->account->get());
        self::assertSame('UNEXPECTED_RESPONSE', $err->code);
        self::assertSame(302, $err->status);
        self::assertStringContainsString('redirect', $err->getMessage());
        self::assertCount(1, $t->calls);
    }

    public function testTheKeyNeverLeaksFromTheClientOrItsParts(): void
    {
        [$client] = self::makeClient(new FakeTransport(), null, ['webhookSecret' => 'whsec_do_not_print_0123']);
        ob_start();
        var_dump($client, $client->orders, $client->catalog, $client->webhooks, $client->account, $client->players);
        $varDump = (string) ob_get_clean();
        $dumps = [
            (string) $client,
            (string) json_encode($client),
            print_r($client, true),
            $varDump,
            var_export($client, true),
            print_r($client->orders, true),
            var_export($client->orders, true),
            (string) json_encode($client->orders),
            (string) json_encode((array) $client),
            print_r((array) $client->webhooks, true),
            var_export(get_object_vars($client), true),
        ];
        foreach ($dumps as $d) {
            self::assertStringNotContainsString(self::KEY_SECRET, $d, 'secret leaked in: ' . substr($d, 0, 120));
            self::assertStringNotContainsString('whsec_do_not_print_0123', $d, 'webhook secret leaked');
        }
        self::assertStringContainsString(self::KEY_ID, (string) $client);
        self::assertStringContainsString('****', (string) $client);
        self::assertSame(['keyId' => self::KEY_ID, 'apiKey' => self::KEY_ID . '.****', 'baseUrl' => self::BASE], json_decode((string) json_encode($client), true));

        try {
            serialize($client);
            self::fail('a client must not serialize');
        } catch (\LogicException $e) {
            self::assertStringNotContainsString(self::KEY_SECRET, $e->getMessage());
        }
    }

    public function testTheKeyNeverLeaksIntoErrorTextEvenWhenTheServerEchoesIt(): void
    {
        $echo = 'upstream said: Authorization: Bearer ' . self::KEY . ' (secret ' . self::KEY_SECRET . ')';
        $t = new FakeTransport(
            self::text(400, $echo),
            self::json(400, ['success' => false, 'error' => ['code' => 'INVALID_API_KEY', 'message' => 'bad key ' . self::KEY, 'action' => 'FIX_INPUT', 'retryable' => false, 'retry_after' => null]]),
            new TransportException('fetch failed for ' . self::KEY),
            new TransportException('fetch failed for ' . self::KEY),
            new TransportException('fetch failed for ' . self::KEY)
        );
        [$client] = self::makeClient($t);
        $errors = [];
        $errors[] = $this->catchErr(fn () => $client->account->get());
        $errors[] = $this->catchErr(fn () => $client->account->get());
        $errors[] = $this->catchErr(fn () => $client->account->get());
        self::assertSame(['UNEXPECTED_RESPONSE', 'INVALID_API_KEY', 'CONNECTION_ERROR'], array_map(static fn ($e) => $e->code, $errors));
        foreach ($errors as $e) {
            ob_start();
            var_dump($e);
            $varDump = (string) ob_get_clean();
            $dumps = [$e->getMessage(), (string) $e, $e->getTraceAsString(), (string) json_encode($e), (string) json_encode($e->raw), (string) json_encode($e->details), print_r($e, true), $varDump];
            foreach ($dumps as $d) {
                self::assertStringNotContainsString(self::KEY_SECRET, $d, 'secret leaked (' . $e->code . '): ' . substr($d, 0, 160));
            }
        }
        self::assertStringContainsString('****', $errors[0]->details['body']);
    }

    public function testVersionAndNewOrderIdMakesUuidV4(): void
    {
        self::assertSame('1.0.0', Client::VERSION);
        $changelog = (string) file_get_contents(__DIR__ . '/../../CHANGELOG.md');
        self::assertStringContainsString('## 1.0.0', $changelog);
        $a = Client::newOrderId();
        $b = Client::newOrderId();
        self::assertMatchesRegularExpression(self::UUID_V4, $a);
        self::assertMatchesRegularExpression(self::UUID_V4, $b);
        self::assertNotSame($a, $b);
    }

    public function testErrorCodeConstantsMatchTheCatalogFileAndTheGenerator(): void
    {
        $catalogPath = self::specPath('error-catalog.json');
        $catalog = json_decode((string) file_get_contents($catalogPath), true, 512, JSON_THROW_ON_ERROR);
        foreach ($catalog['codes'] as $e) {
            self::assertSame($e['code'], constant(ErrorCode::class . '::' . $e['code']));
        }
        foreach ($catalog['sdkCodes'] as $e) {
            self::assertSame($e['code'], constant(ErrorCode::class . '::' . $e['code']));
            $entry = ErrorCode::entry($e['code']);
            self::assertNotNull($entry);
            self::assertSame($e['action'], $entry['action']);
            self::assertSame($e['retryable'], $entry['retryable']);
        }
        $constants = (new \ReflectionClass(ErrorCode::class))->getConstants();
        unset($constants['CATALOG']);
        self::assertCount(count(ErrorCode::CATALOG), $constants);

        require_once __DIR__ . '/../../bin/gen-error-codes.php';
        self::assertSame(
            \shop2topup_render_error_codes($catalog),
            file_get_contents(__DIR__ . '/../../src/ErrorCode.php'),
            'src/ErrorCode.php is out of date: run php bin/gen-error-codes.php'
        );
    }

    public function testAPsr18ClientWithPsr17FactoriesWorksAsTheTransport(): void
    {
        $psr = new class () implements ClientInterface {
            /** @var list<RequestInterface> */
            public array $seen = [];

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->seen[] = $request;
                if (str_contains($request->getUri()->getPath(), '/fail/')) {
                    throw new class ($request) extends \RuntimeException implements NetworkExceptionInterface {
                        public function __construct(private RequestInterface $request)
                        {
                            parent::__construct('Connection refused');
                        }

                        public function getRequest(): RequestInterface
                        {
                            return $this->request;
                        }
                    };
                }
                if ($request->getMethod() === 'POST') {
                    return new Response(200, ['Content-Type' => 'application/json'], '{"success":true,"data":{"player_id":"7","player_name":"' . md5((string) $request->getBody()) . '"}}');
                }
                return new Response(200, ['Content-Type' => 'application/json'], '{"success":true,"account":{"email":"psr@x.test","wallet":0.1}}');
            }
        };
        $factory = new Psr17Factory();
        $clock = new Support\FakeClock();
        $client = new Client(self::KEY, ['baseUrl' => self::BASE, 'transport' => $psr, 'requestFactory' => $factory, 'streamFactory' => $factory, 'clock' => [$clock, 'clock'], 'sleep' => [$clock, 'sleep']]);
        $acc = $client->account->get();
        self::assertSame('psr@x.test', $acc->email);
        self::assertSame('0.100000', $acc->balance);
        self::assertSame('Bearer ' . self::KEY, $psr->seen[0]->getHeaderLine('Authorization'));
        $check = $client->players->check(packId: 3, playerId: '7');
        self::assertSame(md5('{"sub_category_id":3,"player_id":"7"}'), $check->playerName, 'the body bytes reach the PSR-18 client unchanged');
        self::assertSame('application/json', $psr->seen[1]->getHeaderLine('Content-Type'));

        $failing = new Client(self::KEY, ['baseUrl' => self::BASE . '/fail', 'transport' => $psr, 'requestFactory' => $factory, 'streamFactory' => $factory, 'clock' => [$clock, 'clock'], 'sleep' => [$clock, 'sleep']]);
        try {
            $failing->account->get();
            self::fail('expected CONNECTION_ERROR');
        } catch (Shop2TopupException $e) {
            self::assertSame('CONNECTION_ERROR', $e->code);
        }

        $this->expectException(\InvalidArgumentException::class);
        new Client(self::KEY, ['transport' => $psr]);
    }
}
