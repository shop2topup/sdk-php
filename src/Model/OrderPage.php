<?php

declare(strict_types=1);

namespace Shop2Topup\Model;

/** One page of orders->list(), newest first (no codes in this view). */
final class OrderPage
{
    /**
     * @param list<Order> $orders
     */
    public function __construct(
        public readonly array $orders,
        public readonly int $page,
        public readonly int $limit,
        public readonly int $total,
        public readonly int $totalPages
    ) {
    }
}
