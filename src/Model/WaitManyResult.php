<?php

declare(strict_types=1);

namespace Shop2Topup\Model;

/** orders->waitMany(): never throws on timeout; unfinished orders are in $pending. */
final class WaitManyResult
{
    /**
     * @param list<Order>  $finished  completed, refunded or partial
     * @param list<Order>  $pending   still pending when the timeout came (last state seen)
     * @param list<string> $notFound  ids the server does not know
     * @param list<string> $unchecked ids never read before the timeout (only with many ids and a short timeout); normally empty
     */
    public function __construct(
        public readonly array $finished,
        public readonly array $pending,
        public readonly array $notFound,
        public readonly array $unchecked
    ) {
    }
}
