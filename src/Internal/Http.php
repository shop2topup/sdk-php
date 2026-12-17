<?php

declare(strict_types=1);

namespace Shop2Topup\Internal;

use Shop2Topup\Client;
use Shop2Topup\ErrorCode;
use Shop2Topup\Http\HttpRequest;
use Shop2Topup\Http\HttpResponse;
use Shop2Topup\Http\TransportException;
use Shop2Topup\Shop2TopupException;

/**
 * Headers, timeout and the retry rules of SDK_CONTRACT.md §5.
 *
 * The API key and the webhook secret are not properties of this object: they live in a static WeakMap keyed
 * by the object, so var_dump, print_r, var_export, serialize, json_encode and (array) casts never reach them.
 *
 * @internal
 */
final class Http
{
    private const BODY_SNIPPET = 500;

    /** @var \WeakMap<Http, array{key: string, secret: string, webhookSecret: ?string}>|null */
    private static ?\WeakMap $vault = null;

    /** @var callable(HttpRequest): HttpResponse */
    private $transport;
    /** @var callable(): float */
    private $clock;
    /** @var callable(float): void */
    private $sleep;

    /**
     * @param callable(HttpRequest): HttpResponse $transport
     * @param callable(): float                   $clock epoch seconds
     * @param callable(float): void               $sleep seconds
     */
    public function __construct(
        #[\SensitiveParameter] string $apiKey,
        #[\SensitiveParameter] ?string $webhookSecret,
        public readonly string $baseUrl,
        public readonly float $timeout,
        public readonly int $maxRetries,
        public readonly float $maxRetryWait,
        public readonly string $userAgent,
        callable $transport,
        callable $clock,
        callable $sleep
    ) {
        self::$vault ??= new \WeakMap();
        $dot = strpos($apiKey, '.');
        self::$vault[$this] = [
            'key' => $apiKey,
            'secret' => $dot === false ? '' : substr($apiKey, $dot + 1),
            'webhookSecret' => $webhookSecret,
        ];
        $this->transport = $transport;
        $this->clock = $clock;
        $this->sleep = $sleep;
    }

    public function __clone()
    {
        // Cannot happen through the public API (the client never exposes this object); kept safe anyway.
        throw new \LogicException('Shop2Topup: the HTTP core cannot be cloned.');
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return [
            'baseUrl' => $this->baseUrl,
            'timeout' => $this->timeout,
            'maxRetries' => $this->maxRetries,
            'maxRetryWait' => $this->maxRetryWait,
            'userAgent' => $this->userAgent,
        ];
    }

    /** @return array<string, mixed> */
    public function __serialize(): array
    {
        throw new \LogicException('Shop2Topup: the client cannot be serialized; build a new one from your configuration.');
    }

    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        throw new \LogicException('Shop2Topup: the client cannot be unserialized.');
    }

    public function webhookSecret(): ?string
    {
        return self::$vault[$this]['webhookSecret'] ?? null;
    }

    /** A name bound to the whole key (a wrong secret gives another name); the key cannot be read back from it. */
    public function fingerprint(string $text): string
    {
        return hash_hmac('sha256', $text, self::$vault[$this]['key'] ?? '');
    }

    public function now(): float
    {
        return (float) ($this->clock)();
    }

    public function sleep(float $seconds): void
    {
        if ($seconds > 0) {
            ($this->sleep)($seconds);
        }
    }

    /** Replaces the key, its secret part and the configured webhook secret with **** in any text that leaves the SDK. */
    public function redact(string $text): string
    {
        $v = self::$vault[$this] ?? null;
        if ($v === null) {
            return $text;
        }
        if ($v['key'] !== '' && str_contains($text, $v['key'])) {
            $text = str_replace($v['key'], '****', $text);
        }
        if (strlen($v['secret']) >= 4 && str_contains($text, $v['secret'])) {
            $text = str_replace($v['secret'], '****', $text);
        }
        $wh = $v['webhookSecret'];
        if ($wh !== null && strlen($wh) >= 4 && str_contains($text, $wh)) {
            $text = str_replace($wh, '****', $text);
        }
        return $text;
    }

    /**
     * SDK_CONTRACT.md §10.17: the attempt may have reached the server and created an order (a transport error,
     * TIMEOUT, UNEXPECTED_RESPONSE or any 5xx).
     */
    public static function isUncertain(Shop2TopupException $e): bool
    {
        return $e->is(ErrorCode::CONNECTION_ERROR) || $e->is(ErrorCode::TIMEOUT) || $e->is(ErrorCode::UNEXPECTED_RESPONSE) || $e->getStatus() >= 500;
    }

    /**
     * @param array<string, scalar|null> $query
     */
    public function url(string $path, array $query = []): string
    {
        $pairs = [];
        foreach ($query as $k => $v) {
            if ($v === null) {
                continue;
            }
            if (is_bool($v)) {
                $v = $v ? 'true' : 'false';
            }
            $pairs[] = rawurlencode($k) . '=' . rawurlencode((string) $v);
        }
        return $this->baseUrl . $path . ($pairs === [] ? '' : '?' . implode('&', $pairs));
    }

    /**
     * Sends the request with the §5 retry rules.
     *
     * @param 'GET'|'POST'               $method
     * @param array<string, scalar|null> $query
     * @param string|null                $body     JSON text, serialised once by the caller so every attempt sends the same bytes
     * @param bool                       $retry429 false inside wait / waitMany / listAll: a 429 goes back to the poll loop at once
     * @param int|null                   $maxRetries extra attempts for this request only; null = the client's
     * @param bool                       $sawUncertain set to true as soon as one attempt had an uncertain outcome (isUncertain); buy() reads it (§10.17)
     *
     * @return array{body: array<string, mixed>, text: string, status: int} the decoded (marked) JSON object of a 2xx answer;
     *                                                                   text is the exact body (redact it before it goes into an error)
     */
    public function request(string $method, string $path, array $query = [], ?string $body = null, bool $retry429 = true, bool &$sawUncertain = false, ?int $maxRetries = null): array
    {
        $url = $this->url($path, $query);
        $retries = 0;
        while (true) {
            try {
                return $this->attempt($method, $path, $url, $body);
            } catch (Shop2TopupException $e) {
                if (self::isUncertain($e)) {
                    $sawUncertain = true;
                }
                $delay = $this->retryDelay($e, $retries + 1, $retry429);
                if ($delay === null || $retries >= ($maxRetries ?? $this->maxRetries)) {
                    throw $e;
                }
                $retries++;
                $this->sleep($delay);
            }
        }
    }

    /**
     * §5 + §10.1: seconds to wait before retry number $n (1-based), or null when the error is not retried.
     */
    public function retryDelay(Shop2TopupException $e, int $n, bool $allow429): ?float
    {
        $status = $e->getStatus();
        $retryAfter = $e->getRetryAfter();
        if ($status === 429 && !$allow429) {
            return null;
        }
        if ($e->is(ErrorCode::CONNECTION_ERROR) || $e->is(ErrorCode::TIMEOUT)) {
            return $this->backoff($n);
        }
        if ($status >= 300 && $status < 400) {
            return null; // any 3xx: UNEXPECTED_RESPONSE, never retried (§10.18)
        }
        if ($e->is(ErrorCode::UNEXPECTED_RESPONSE) && $status < 500 && $status !== 429) {
            // §10.18 (amended): never retried below 500, except a 429 (a proxy rate limit without our envelope)
            // whose Retry-After is within maxRetryWait (checked below).
            return null;
        }
        if ($retryAfter !== null && $retryAfter > $this->maxRetryWait) {
            return null;
        }
        if ($status >= 500) {
            return $retryAfter !== null ? $retryAfter + self::jitter() : $this->backoff($n);
        }
        if ($e->isRetryable() && $retryAfter !== null) {
            return $retryAfter + self::jitter();
        }
        return null;
    }

    private function backoff(int $n): float
    {
        return 0.5 * (2 ** ($n - 1)) + self::jitter();
    }

    private static function jitter(): float
    {
        return random_int(0, 250) / 1000;
    }

    /**
     * @param 'GET'|'POST' $method
     * @return array{body: array<string, mixed>, text: string, status: int}
     */
    private function attempt(string $method, string $path, string $url, ?string $body): array
    {
        $where = $method . ' ' . $path;
        $headers = [
            'Authorization' => 'Bearer ' . (self::$vault[$this]['key'] ?? ''),
            'Accept' => 'application/json',
            'User-Agent' => $this->userAgent,
        ];
        if ($method === 'POST') {
            $headers['Content-Type'] = 'application/json';
        }

        try {
            $response = ($this->transport)(new HttpRequest($method, $url, $headers, $body, $this->timeout));
        } catch (TransportException $e) {
            if ($e->timedOut) {
                throw Shop2TopupException::sdk(ErrorCode::TIMEOUT, sprintf('No answer from the Shop2Topup API within %s s (%s).', self::num($this->timeout), $where));
            }
            throw Shop2TopupException::sdk(
                ErrorCode::CONNECTION_ERROR,
                sprintf('Could not reach the Shop2Topup API (%s): %s', $where, $this->redact($e->getMessage())),
                ['details' => $e->cause !== null ? ['cause' => $this->redact($e->cause)] : []]
            );
        } catch (\Exception $e) {
            throw Shop2TopupException::sdk(
                ErrorCode::CONNECTION_ERROR,
                sprintf('Could not reach the Shop2Topup API (%s): %s', $where, $this->redact($e->getMessage())),
                ['details' => ['cause' => (new \ReflectionClass($e))->getShortName()]]
            );
        }
        if (!$response instanceof HttpResponse) {
            throw new \UnexpectedValueException('Shop2Topup: the transport must return a ' . HttpResponse::class . '.');
        }

        $status = $response->status;
        $text = $response->body;
        $headerRetryAfter = self::parseRetryAfter($response->header('retry-after'), $this->now());

        // Any 3xx is UNEXPECTED_RESPONSE whatever its body (§10.7, §10.18): a JSON envelope inside a redirect is never
        // read as an API refusal (e.g. a DUPLICATE_ORDER that would trigger a read).
        if ($status >= 300 && $status < 400) {
            throw $this->unexpected($status, $this->redact($text), $headerRetryAfter, sprintf('the API answered a redirect (HTTP %d), which the SDK does not follow; check baseUrl', $status));
        }
        // The body is decoded from the exact text received: redaction never alters a body parsed into models (§10.18)
        // — a secret-looking substring inside an order UUID must come back unchanged.
        [$parsed, $decoded] = Json::decode($text);

        if ($status >= 200 && $status < 300 && $parsed && Json::isRecord($decoded) && ($decoded['success'] ?? null) !== false) {
            /** @var array<string, mixed> $decoded */
            return ['body' => $decoded, 'text' => $text, 'status' => $status];
        }
        // Error path only: everything that goes into the exception (message, details, raw, snippet) is redacted.
        if ($parsed) {
            $err = Shop2TopupException::fromBody($this->redactValue($decoded), $status, $headerRetryAfter);
            if ($err !== null) {
                throw $err;
            }
        }
        throw $this->unexpected($status, $this->redact($text), $headerRetryAfter, $parsed ? 'the JSON is not the documented shape' : 'the body is not JSON');
    }

    /** redact() applied to every string (string keys included) of a decoded JSON value; marked numbers are left as they are. */
    private function redactValue(mixed $v): mixed
    {
        if (is_string($v)) {
            return Json::isMarked($v) ? $v : $this->redact($v);
        }
        if (!is_array($v)) {
            return $v;
        }
        $out = [];
        foreach ($v as $k => $item) {
            $out[is_string($k) ? $this->redact($k) : $k] = $this->redactValue($item);
        }
        return $out;
    }

    /** UNEXPECTED_RESPONSE with the first 500 characters of the body; the caller passes it already redacted. */
    public function unexpected(int $status, string $safeText, int|float|null $retryAfter, string $why): Shop2TopupException
    {
        return Shop2TopupException::sdk(
            ErrorCode::UNEXPECTED_RESPONSE,
            sprintf('Unexpected answer from the Shop2Topup API (HTTP %d): %s.', $status, $why),
            ['status' => $status, 'retryAfter' => $retryAfter, 'details' => ['body' => self::snippet($safeText)]]
        );
    }

    /** A 2xx answer without the documented shape. $text is the exact body (§10.18): only the snippet is redacted. */
    public function shapeError(string $text, string $why): Shop2TopupException
    {
        return $this->unexpected(200, $this->redact($text), null, $why);
    }

    /** The first 500 characters (UTF-8 aware without mbstring). */
    private static function snippet(string $text): string
    {
        if (strlen($text) <= self::BODY_SNIPPET) {
            return $text;
        }
        if (preg_match('/^.{0,' . self::BODY_SNIPPET . '}/us', $text, $m) === 1) {
            return $m[0];
        }
        return substr($text, 0, self::BODY_SNIPPET);
    }

    /** A Retry-After header (delta-seconds or an HTTP date) → seconds, or null. */
    public static function parseRetryAfter(?string $value, float $now): int|float|null
    {
        if ($value === null) {
            return null;
        }
        $v = trim($value);
        if (preg_match('/^\d+(\.\d+)?$/D', $v) === 1) {
            return str_contains($v, '.') ? (float) $v : (int) $v;
        }
        $at = strtotime($v);
        if ($at === false) {
            return null;
        }
        return max(0, (int) ceil($at - $now));
    }

    private static function num(float $v): string
    {
        return rtrim(rtrim(sprintf('%.3F', $v), '0'), '.');
    }

    /** The User-Agent: shop2topup-php/<version> (php/<version>) [+ the caller's]. */
    public static function userAgent(?string $extra): string
    {
        $own = 'shop2topup-php/' . Client::VERSION . ' (php/' . PHP_VERSION . ')';
        return $extra !== null && trim($extra) !== '' ? $own . ' ' . trim($extra) : $own;
    }
}
