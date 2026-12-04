<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit\Support;

use Shop2Topup\Http\HttpRequest;
use Shop2Topup\Http\HttpResponse;
use Shop2Topup\Http\TransportException;

/**
 * A scripted transport. Each call consumes the next responder:
 * an HttpResponse, a \Throwable (thrown: a transport failure), the string 'hang' (an attempt that times out),
 * or a callable(HttpRequest): one of those.
 */
final class FakeTransport
{
    /** @var list<HttpRequest> */
    public array $calls = [];
    /** @var list<mixed> */
    private array $queue;

    public function __construct(mixed ...$responders)
    {
        $this->queue = array_values($responders);
    }

    public function __invoke(HttpRequest $request): HttpResponse
    {
        $this->calls[] = $request;
        if ($this->queue === []) {
            throw new \LogicException('fake transport: unexpected call ' . $request->method . ' ' . $request->url);
        }
        $r = array_shift($this->queue);
        if (is_callable($r) && !is_string($r)) {
            $r = $r($request);
        }
        if ($r === 'hang') {
            throw new TransportException('Operation timed out after ' . (int) ($request->timeout * 1000) . ' milliseconds', true, 'curl_28');
        }
        if ($r instanceof \Throwable) {
            throw $r;
        }
        if (!$r instanceof HttpResponse) {
            throw new \LogicException('fake transport: bad responder');
        }
        return $r;
    }

    public function remaining(): int
    {
        return count($this->queue);
    }

    /** Path after the base URL, without the query. */
    public function path(int $i): string
    {
        $url = $this->calls[$i]->url;
        $path = (string) parse_url($url, PHP_URL_PATH);
        return (string) preg_replace('#^/endpoints/v1#', '', $path);
    }

    /** @return array<string, string> */
    public function query(int $i): array
    {
        parse_str((string) parse_url($this->calls[$i]->url, PHP_URL_QUERY), $q);
        /** @var array<string, string> $q */
        return $q;
    }

    /** @return mixed the decoded body of call $i */
    public function json(int $i): mixed
    {
        return json_decode((string) $this->calls[$i]->body, true);
    }
}
