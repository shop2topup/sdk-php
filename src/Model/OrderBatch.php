<?php

declare(strict_types=1);

namespace Shop2Topup\Model;

/** orders->getMany(): the orders found and the ids the server does not know. */
final class OrderBatch
{
    /**
     * @param list<Order>  $orders
     * @param list<string> $notFound
     */
    public function __construct(
        public readonly array $orders,
        public readonly array $notFound
    ) {
    }
}
