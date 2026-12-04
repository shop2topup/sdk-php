<?php

declare(strict_types=1);

namespace Shop2Topup\Http;

/**
 * Adapter for any PSR-18 client (Guzzle, Symfony HttpClient, ...) with PSR-17 request and stream factories.
 * The PSR packages are not required by this SDK: the types are checked at run time.
 *
 * The per-attempt timeout is the client's own setting (PSR-18 has none): configure it on your client.
 * Configure the client NOT to follow redirects: redirects are the injected client's business, and some follow them by
 * default (Symfony HttpClient: ['max_redirects' => 0]). The SDK still refuses any 3xx it sees (UNEXPECTED_RESPONSE).
 */
final class Psr18Transport
{
    private object $client;
    private object $requestFactory;
    private object $streamFactory;

    public function __construct(object $client, object $requestFactory, object $streamFactory)
    {
        if (!$client instanceof \Psr\Http\Client\ClientInterface) {
            throw new \InvalidArgumentException('Shop2Topup: the transport must implement Psr\Http\Client\ClientInterface or be a callable.');
        }
        if (!$requestFactory instanceof \Psr\Http\Message\RequestFactoryInterface) {
            throw new \InvalidArgumentException('Shop2Topup: a PSR-18 transport needs the `requestFactory` option (Psr\Http\Message\RequestFactoryInterface).');
        }
        if (!$streamFactory instanceof \Psr\Http\Message\StreamFactoryInterface) {
            throw new \InvalidArgumentException('Shop2Topup: a PSR-18 transport needs the `streamFactory` option (Psr\Http\Message\StreamFactoryInterface).');
        }
        $this->client = $client;
        $this->requestFactory = $requestFactory;
        $this->streamFactory = $streamFactory;
    }

    public function __invoke(HttpRequest $request): HttpResponse
    {
        /** @var \Psr\Http\Message\RequestFactoryInterface $factory */
        $factory = $this->requestFactory;
        /** @var \Psr\Http\Message\StreamFactoryInterface $streams */
        $streams = $this->streamFactory;
        /** @var \Psr\Http\Client\ClientInterface $client */
        $client = $this->client;

        $psrRequest = $factory->createRequest($request->method, $request->url);
        foreach ($request->headers as $name => $value) {
            $psrRequest = $psrRequest->withHeader($name, $value);
        }
        if ($request->body !== null) {
            $psrRequest = $psrRequest->withBody($streams->createStream($request->body));
        }

        try {
            $response = $client->sendRequest($psrRequest);
        } catch (\Psr\Http\Client\ClientExceptionInterface $e) {
            $text = $e->getMessage();
            $timedOut = stripos($text, 'timed out') !== false || stripos($text, 'timeout') !== false;
            throw new TransportException($text, $timedOut, (new \ReflectionClass($e))->getShortName());
        }

        $headers = [];
        foreach ($response->getHeaders() as $name => $values) {
            $headers[(string) $name] = implode(', ', $values);
        }
        return new HttpResponse($response->getStatusCode(), $headers, (string) $response->getBody());
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return ['client' => get_class($this->client)];
    }
}
