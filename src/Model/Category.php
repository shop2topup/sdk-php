<?php

declare(strict_types=1);

namespace Shop2Topup\Model;

use Shop2Topup\Internal\Json;
use Shop2Topup\Internal\Read;

/** A category (one game or brand), e.g. "Free Fire Diamonds (Global)". */
final class Category
{
    /**
     * @param int                  $gameId the game (big category) it belongs to
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public readonly int $id,
        public readonly string $name,
        public readonly ?string $description,
        public readonly ?string $imageUrl,
        public readonly int $gameId,
        public readonly ?string $gameName,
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
            Read::str($raw['name'] ?? null) ?? '',
            Read::str($raw['description'] ?? null),
            Read::str($raw['image_url'] ?? null),
            Read::int($raw['big_category_id'] ?? null),
            Read::str($raw['big_category_name'] ?? null),
            Json::unmark($raw)
        );
    }
}
