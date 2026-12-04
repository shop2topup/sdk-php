<?php

declare(strict_types=1);

namespace Shop2Topup\Model;

use Shop2Topup\Internal\Json;
use Shop2Topup\Internal\Money;
use Shop2Topup\Internal\Read;
use Shop2Topup\Internal\Time;

/** catalog->price($packId): the exact price of one pack for your account. */
final class PackPrice
{
    /**
     * @param string                  $price     what one unit costs you (six-decimal string): show it, store it, pass it unchanged as expectedPrice
     * @param string|null             $listPrice undiscounted list price
     * @param string|null             $discount  discount already applied (USD)
     * @param \DateTimeImmutable|null $at        when the price was computed (UTC)
     * @param array<string, mixed>    $raw
     */
    public function __construct(
        public readonly int $packId,
        public readonly ?string $packName,
        public readonly string $price,
        public readonly ?string $listPrice,
        public readonly ?string $discount,
        public readonly bool $inStock,
        public readonly ?\DateTimeImmutable $at,
        public readonly array $raw
    ) {
    }

    /**
     * @internal null when the object has no unit_price
     * @param array<string, mixed> $raw
     */
    public static function fromApi(array $raw): ?self
    {
        $price = Money::from($raw['unit_price'] ?? null);
        if ($price === null) {
            return null;
        }
        return new self(
            Read::int($raw['item_id'] ?? null),
            Read::str($raw['item_name'] ?? null),
            $price,
            Money::from($raw['original_price'] ?? null),
            Money::from($raw['discount_applied'] ?? null),
            ($raw['in_stock'] ?? null) === true,
            Time::parse($raw['timestamp'] ?? null),
            Json::unmark($raw)
        );
    }
}
