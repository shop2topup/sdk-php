<?php

declare(strict_types=1);

namespace Shop2Topup\Http;

/**
 * One HTTP attempt, as handed to a transport (the built-in CurlTransport, a PSR-18 adapter, or your own callable).
 *
 * It carries the Authorization header: print_r / var_dump / json_encode show it masked. Never log $request->headers yourself.
 */
final class HttpRequest implements \JsonSerializable
{
    /**
     * @param 'GET'|'POST'           $method
     * @param array<string, string> $headers header name => value
     * @param float                 $timeout seconds for this attempt
     */
    public function __construct(
        public readonly string $method,
        public readonly string $url,
        public readonly array $headers,
        public readonly ?string $body,
        public readonly float $timeout
    ) {
    }

    /** @return array<string, string> the headers with Authorization masked */
    public function safeHeaders(): array
    {
        $out = [];
        foreach ($this->headers as $name => $value) {
            $out[$name] = strtolower($name) === 'authorization' ? 'Bearer ****' : $value;
        }
        return $out;
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize();
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'method' => $this->method,
            'url' => $this->url,
            'headers' => $this->safeHeaders(),
            'body' => $this->body,
            'timeout' => $this->timeout,
        ];
    }
}
