<?php

declare(strict_types=1);

namespace Shop2Topup\Model;

use Shop2Topup\Internal\Json;
use Shop2Topup\Internal\Money;
use Shop2Topup\Internal\Read;
use Shop2Topup\Internal\Time;

/** One of the `quantity` deliveries of an order. */
final class Unit
{
    /**
     * @param int                  $n      position in the order, 1…n
     * @param string               $status pending, completed or refunded
     * @param string|null          $amount six-decimal string
     * @param list<Code>           $codes
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public readonly int $n,
        public readonly string $status,
        public readonly ?string $playerId,
        public readonly ?string $playerName,
        public readonly ?string $amount,
        public readonly ?\DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $finishedAt,
        public readonly array $codes,
        public readonly array $raw
    ) {
    }

    /**
     * @internal
     * @param array<string, mixed> $raw
     */
    public static function fromApi(array $raw): self
    {
        return new self(
            Read::int($raw['id'] ?? null),
            Read::str($raw['status'] ?? null) ?? 'pending',
            Read::nonEmpty($raw['player_id'] ?? null),
            Read::nonEmpty($raw['player_name'] ?? null),
            Money::from($raw['amount'] ?? null),
            Time::parse($raw['created_at'] ?? null),
            Time::parse($raw['completed_at'] ?? null),
            Code::listFromApi($raw['voucher_codes'] ?? null),
            Json::unmark($raw)
        );
    }
}
