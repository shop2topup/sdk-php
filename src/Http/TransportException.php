<?php

declare(strict_types=1);

namespace Shop2Topup\Http;

/**
 * Thrown by a transport when no HTTP answer arrived (DNS, refused, reset, TLS failure, timeout).
 * The SDK turns it into Shop2TopupException CONNECTION_ERROR, or TIMEOUT when $timedOut is true, and retries it.
 *
 * A custom transport callable throws this; any other \Exception it throws is treated as a connection error too.
 */
final class TransportException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly bool $timedOut = false,
        public readonly ?string $cause = null
    ) {
        parent::__construct($message);
    }
}
