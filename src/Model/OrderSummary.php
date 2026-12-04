<?php

declare(strict_types=1);

namespace Shop2Topup\Model;

use Shop2Topup\Internal\Read;

/** Unit counts of an order: completed + pending + refunded = total. */
final class OrderSummary
{
    public function __construct(
        public readonly int $total,
        public readonly int $completed,
        public readonly int $pending,
        public readonly int $refunded
    ) {
    }

    /**
     * @internal
     * @param array<string, mixed> $raw
     */
    public static function fromApi(array $raw): self
    {
        return new self(
            Read::int($raw['total'] ?? null),
            Read::int($raw['completed'] ?? null),
            Read::int($raw['pending'] ?? null),
            Read::int($raw['refunded'] ?? null)
        );
    }
}
