<?php

declare(strict_types=1);

namespace Shop2Topup\Model;

use Shop2Topup\Internal\Json;
use Shop2Topup\Internal\Money;
use Shop2Topup\Internal\Read;

/** A pack (API: subcategory): the thing you buy, e.g. "FF 100 Diamonds". */
final class Pack
{
    /** Credited to a player account. */
    public const TYPE_TOPUP = 'topup';
    /** Gift card: the order returns codes. */
    public const TYPE_VOUCHER = 'voucher';

    /**
     * @param int                  $id           API item_id: pass it as packId
     * @param string               $type         'topup' or 'voucher' (or a newer type)
     * @param bool                 $inStock      refreshed about once a minute; a guide, not a reservation
     * @param string|null          $price        your unit price from the list, six decimals; null when prices are locked.
     *                                           catalog->price($packId)->price is the exact value to show and pass as expectedPrice
     * @param bool                 $pricesLocked true when the account's prices are hidden (never reloaded, first 7 days over)
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly ?string $description,
        public readonly ?string $imageUrl,
        public readonly int $categoryId,
        public readonly ?string $categoryName,
        public readonly string $type,
        public readonly bool $inStock,
        public readonly ?string $price,
        public readonly bool $pricesLocked,
        public readonly array $raw
    ) {
    }

    /**
     * @internal
     * @param array<string, mixed> $raw
     */
    public static function fromApi(array $raw, bool $pricesLocked): self
    {
        $type = Read::str($raw['product_type'] ?? null) ?? (($raw['returns_voucher'] ?? null) === true ? self::TYPE_VOUCHER : self::TYPE_TOPUP);
        return new self(
            Read::int($raw['item_id'] ?? ($raw['id'] ?? null)),
            Read::str($raw['name'] ?? null) ?? '',
            Read::str($raw['description'] ?? null),
            Read::str($raw['image_url'] ?? null),
            Read::int($raw['category_id'] ?? null),
            Read::str($raw['category_name'] ?? null),
            $type,
            ($raw['in_stock'] ?? null) === true,
            $pricesLocked ? null : Money::from($raw['price'] ?? null),
            $pricesLocked,
            Json::unmark($raw)
        );
    }
}
