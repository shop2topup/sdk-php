<?php

declare(strict_types=1);

namespace Shop2Topup\Http;

/**
 * What a transport returns: the status, the headers and the body text exactly as received.
 * Redirects are never followed: a 3xx comes back as is (the SDK turns it into UNEXPECTED_RESPONSE).
 */
final class HttpResponse
{
    /** @var array<string, string> lower-case header name => value */
    public readonly array $headers;

    /**
     * @param array<string, string|list<string>> $headers any case; a list of values is joined with ", "
     */
    public function __construct(
        public readonly int $status,
        array $headers = [],
        public readonly string $body = ''
    ) {
        $normalised = [];
        foreach ($headers as $name => $value) {
            $normalised[strtolower((string) $name)] = is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value;
        }
        $this->headers = $normalised;
    }

    /** A header value (case-insensitive name), or null. */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
