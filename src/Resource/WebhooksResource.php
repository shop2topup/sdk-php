<?php

declare(strict_types=1);

namespace Shop2Topup\Resource;

use Shop2Topup\Internal\Http;
use Shop2Topup\Model\WebhookEvent;
use Shop2Topup\Shop2TopupException;
use Shop2Topup\Webhook;

/** $client->webhooks: Webhook::verify() with the client's webhookSecret and clock as defaults. */
final class WebhooksResource
{
    /** @internal */
    public function __construct(private readonly Http $http)
    {
    }

    /**
     * Verifies a delivery on its raw body. See Webhook::verify().
     *
     * @param string                            $rawBody   the raw body string (a PSR-7 stream: (string) $request->getBody())
     * @param string|list<string>|null          $signatureHeader
     * @param string|false|null                 $secret    default: the client's webhookSecret option
     * @param \DateTimeInterface|int|float|null $now       default: the client's clock
     *
     * @throws Shop2TopupException
     */
    public function verify(
        mixed $rawBody,
        mixed $signatureHeader,
        #[\SensitiveParameter] string|false|null $secret = null,
        int|float $tolerance = Webhook::DEFAULT_TOLERANCE,
        \DateTimeInterface|int|float|null $now = null
    ): WebhookEvent {
        $useSecret = is_string($secret) && $secret !== '' ? $secret : $this->http->webhookSecret();
        return Webhook::verify($rawBody, $signatureHeader, $useSecret, $tolerance, $now ?? $this->http->now());
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return [];
    }
}
