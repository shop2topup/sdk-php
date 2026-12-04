<?php

declare(strict_types=1);

namespace Shop2Topup\Http;

/**
 * The default transport: ext-curl, no redirects followed, the attempt's timeout enforced by curl.
 *
 * Usable on its own as a callable: (new CurlTransport())($request).
 */
final class CurlTransport
{
    /**
     * @param array<int, mixed> $curlOptions extra CURLOPT_* values (proxy, CA bundle...). They cannot turn redirects back on.
     */
    public function __construct(private readonly array $curlOptions = [])
    {
        if (!function_exists('curl_init')) {
            throw new \LogicException('Shop2Topup: ext-curl is not loaded; install it or pass a PSR-18 client as the `transport` option.');
        }
    }

    public function __invoke(HttpRequest $request): HttpResponse
    {
        $ch = curl_init();
        if ($ch === false) {
            throw new TransportException('curl_init failed', false, 'curl_init');
        }

        $headerLines = [];
        foreach ($request->headers as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        $headerLines[] = 'Expect:';

        $responseHeaders = [];
        $timeoutMs = max(1, (int) round($request->timeout * 1000));

        $options = $this->curlOptions;
        $options[CURLOPT_URL] = $request->url;
        $options[CURLOPT_RETURNTRANSFER] = true;
        $options[CURLOPT_HTTPHEADER] = $headerLines;
        $options[CURLOPT_FOLLOWLOCATION] = false;
        $options[CURLOPT_TIMEOUT_MS] = $timeoutMs;
        $options[CURLOPT_CONNECTTIMEOUT_MS] = $timeoutMs;
        $options[CURLOPT_NOSIGNAL] = true;
        $options[CURLOPT_ENCODING] = '';
        $options[CURLOPT_HEADER] = false;
        $options[CURLOPT_HEADERFUNCTION] = static function ($handle, string $line) use (&$responseHeaders): int {
            $trimmed = trim($line);
            if (stripos($trimmed, 'HTTP/') === 0) {
                $responseHeaders = [];
            } elseif ($trimmed !== '' && str_contains($trimmed, ':')) {
                [$name, $value] = explode(':', $trimmed, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }
            return strlen($line);
        };
        if ($request->method === 'POST') {
            $options[CURLOPT_POST] = true;
            $options[CURLOPT_POSTFIELDS] = $request->body ?? '';
        } else {
            $options[CURLOPT_HTTPGET] = true;
        }
        curl_setopt_array($ch, $options);

        $body = curl_exec($ch);
        if ($body === false || !is_string($body)) {
            $errno = curl_errno($ch);
            $message = curl_error($ch);
            unset($ch);
            $timedOut = $errno === CURLE_OPERATION_TIMEDOUT;
            throw new TransportException($message !== '' ? $message : 'curl error ' . $errno, $timedOut, 'curl_' . $errno);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        unset($ch);

        return new HttpResponse($status, $responseHeaders, $body);
    }
}
