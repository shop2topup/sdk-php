<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit;

use Nyholm\Psr7\Stream;
use PHPUnit\Framework\Attributes\DataProvider;
use Shop2Topup\Client;
use Shop2Topup\Model\WebhookEvent;
use Shop2Topup\Shop2TopupException;
use Shop2Topup\Tests\Unit\Support\FakeTransport;
use Shop2Topup\Webhook;

final class WebhooksTest extends TestCase
{
    /** @return array<string, mixed> */
    private static function file(): array
    {
        return json_decode((string) file_get_contents(self::specPath('webhook_vectors.json')), true, 512, JSON_THROW_ON_ERROR);
    }

    /** @return iterable<string, array{0: array<string, mixed>}> */
    public static function vectors(): iterable
    {
        foreach (self::file()['vectors'] as $v) {
            yield $v['name'] => [$v];
        }
    }

    /** `useSecret` present → that secret (null = no secret); absent → the file's secret. */
    private static function secretFor(array $v): ?string
    {
        return array_key_exists('useSecret', $v) ? $v['useSecret'] : self::file()['secret'];
    }

    /** @param array<string, mixed> $v */
    private static function check(array $v, WebhookEvent $event): void
    {
        $e = $v['expectEvent'] ?? null;
        $body = json_decode($v['body'], true);
        self::assertSame($body, $event->raw);
        if ($e === null) {
            return;
        }
        self::assertSame($e['type'], $event->type);
        self::assertEquals(new \DateTimeImmutable($body['timestamp']), $event->sentAt);
        self::assertSame('UTC', $event->sentAt->getTimezone()->getName());
        if (array_key_exists('order', $e) && $e['order'] === null) {
            self::assertNull($event->order);
        }
        if (isset($e['orderId'])) {
            self::assertSame($e['orderId'], $event->order?->id);
        }
        if (isset($e['status'])) {
            self::assertSame($e['status'], $event->order?->status);
        }
        if (isset($e['charged'])) {
            self::assertSame($e['charged'], $event->order?->charged);
        }
        if (array_key_exists('codes', $e)) {
            self::assertCount($e['codes'], $event->order->codes ?? []);
        }
        if (isset($e['firstCode'])) {
            self::assertSame($e['firstCode'], $event->order?->codes[0]->code);
        }
        if (array_key_exists('playerName', $e)) {
            self::assertSame($e['playerName'], $event->order?->playerName);
        }
        if (isset($e['summary'])) {
            $s = $event->order?->summary;
            self::assertNotNull($s);
            self::assertSame($e['summary'], ['total' => $s->total, 'completed' => $s->completed, 'pending' => $s->pending, 'refunded' => $s->refunded]);
        }
        if (isset($e['messageStartsWith'])) {
            self::assertStringStartsWith($e['messageStartsWith'], (string) $event->message);
        }
    }

    public function testTheVectorFileHasEveryVector(): void
    {
        self::assertGreaterThanOrEqual(17, count(self::file()['vectors']));
    }

    /** @param array<string, mixed> $v */
    #[DataProvider('vectors')]
    public function testStandaloneVerifyWithAStringBody(array $v): void
    {
        $event = null;
        $error = null;
        try {
            $event = Webhook::verify($v['body'], $v['signature'], secret: self::secretFor($v), tolerance: $v['tolerance'], now: new \DateTimeImmutable($v['now']));
        } catch (Shop2TopupException $e) {
            $error = $e;
        }
        if ($v['expect'] === 'ok') {
            self::assertNull($error, $error?->getMessage() ?? '');
            self::assertNotNull($event);
            self::check($v, $event);
        } else {
            self::assertNotNull($error, 'expected ' . $v['expect']);
            self::assertSame($v['expect'], $error->code);
            self::assertSame('FIX_INPUT', $error->action);
            self::assertFalse($error->retryable);
        }
    }

    /** @param array<string, mixed> $v */
    #[DataProvider('vectors')]
    public function testClientVerifyWithAStreamStringBodySecretAndClockFromTheClient(array $v): void
    {
        $secret = self::secretFor($v);
        $now = (float) (new \DateTimeImmutable($v['now']))->format('U.u');
        $options = ['transport' => new FakeTransport(), 'clock' => static fn (): float => $now];
        if ($secret !== null) {
            $options['webhookSecret'] = $secret;
        }
        $client = new Client(self::KEY, $options);
        $event = null;
        $error = null;
        try {
            // A PSR-7 body is passed as its string (§10.19: only a string is accepted).
            $event = $client->webhooks->verify((string) Stream::create($v['body']), [$v['signature']], tolerance: $v['tolerance']);
        } catch (Shop2TopupException $e) {
            $error = $e;
        }
        if ($v['expect'] === 'ok') {
            self::assertNull($error, $error?->getMessage() ?? '');
            self::assertNotNull($event);
            self::check($v, $event);
        } else {
            self::assertSame($v['expect'], $error?->code);
        }
    }

    public function testSecretArgumentWinsOverTheClientSecretDefaultToleranceIs300(): void
    {
        $file = self::file();
        $v = array_values(array_filter($file['vectors'], static fn ($x) => $x['name'] === 'test_event'))[0];
        $client = new Client(self::KEY, ['transport' => new FakeTransport(), 'webhookSecret' => 'wrong', 'clock' => static fn (): float => (float) strtotime($v['now'])]);
        self::assertSame('webhook.test', $client->webhooks->verify($v['body'], $v['signature'], secret: $file['secret'])->type);
        $at = (float) strtotime('2026-12-02T10:00:00Z');
        self::assertSame('webhook.test', Webhook::verify($v['body'], $v['signature'], secret: $file['secret'], now: $at + 300)->type);
        try {
            Webhook::verify($v['body'], $v['signature'], secret: $file['secret'], now: $at + 301);
            self::fail('expected WEBHOOK_TIMESTAMP_TOO_OLD');
        } catch (Shop2TopupException $e) {
            self::assertSame('WEBHOOK_TIMESTAMP_TOO_OLD', $e->code);
        }
    }

    public function testAParsedBodyIsRefusedHeaderListAndGetenvFalseHandled(): void
    {
        $file = self::file();
        $v = array_values(array_filter($file['vectors'], static fn ($x) => $x['name'] === 'test_event'))[0];
        $now = new \DateTimeImmutable($v['now']);
        foreach ([json_decode($v['body'], true), json_decode($v['body'])] as $parsed) {
            try {
                Webhook::verify($parsed, $v['signature'], secret: $file['secret'], now: $now);
                self::fail('a parsed body must be refused');
            } catch (Shop2TopupException $e) {
                self::assertSame('WEBHOOK_SIGNATURE_INVALID', $e->code);
            }
        }
        self::assertSame('webhook.test', Webhook::verify($v['body'], [$v['signature']], secret: $file['secret'], now: $now)->type);
        foreach ([false, null, ''] as $missing) {
            try {
                Webhook::verify($v['body'], $v['signature'], secret: $missing, now: $now);
                self::fail('expected WEBHOOK_SECRET_MISSING');
            } catch (Shop2TopupException $e) {
                self::assertSame('WEBHOOK_SECRET_MISSING', $e->code);
            }
        }
        try {
            Webhook::verify($v['body'], [$v['signature'], $v['signature']], secret: $file['secret'], now: $now);
            self::fail('two signature headers must be refused');
        } catch (Shop2TopupException $e) {
            self::assertSame('WEBHOOK_SIGNATURE_INVALID', $e->code);
        }
    }

    public function testTheSecretNeverAppearsInVerifyErrors(): void
    {
        $file = self::file();
        $v = array_values(array_filter($file['vectors'], static fn ($x) => $x['name'] === 'tampered_body'))[0];
        try {
            Webhook::verify($v['body'], $v['signature'], secret: $file['secret'], now: new \DateTimeImmutable($v['now']));
            self::fail('expected WEBHOOK_SIGNATURE_INVALID');
        } catch (Shop2TopupException $e) {
            ob_start();
            var_dump($e);
            $dump = (string) ob_get_clean();
            foreach ([(string) $e, $e->getMessage(), print_r($e, true), $dump, (string) json_encode($e)] as $text) {
                self::assertStringNotContainsString($file['secret'], $text);
            }
        }
    }
}
