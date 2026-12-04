<?php

declare(strict_types=1);

namespace Shop2Topup\Model;

use Shop2Topup\Internal\Json;
use Shop2Topup\Internal\Read;

/** players->check(): show playerName to the buyer before payment. */
final class PlayerCheck
{
    /**
     * @param bool                 $needed     false when this pack needs no player check (a success: go on and buy)
     * @param string|null          $playerName the in-game name
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public readonly bool $needed,
        public readonly ?string $playerId,
        public readonly ?string $playerName,
        public readonly ?string $region,
        public readonly ?string $zoneId,
        public readonly array $raw
    ) {
    }

    /**
     * @internal
     * @param array<string, mixed> $raw
     */
    public static function fromApi(array $raw, string $askedPlayerId): self
    {
        if (($raw['validated'] ?? null) === false && ($raw['reason'] ?? null) === 'NO_PLAYER_VALIDATION_REQUIRED') {
            return new self(false, null, null, null, null, Json::unmark($raw));
        }
        return new self(
            true,
            Read::nonEmpty($raw['player_id'] ?? null) ?? $askedPlayerId,
            Read::nonEmpty($raw['player_name'] ?? null),
            Read::nonEmpty($raw['region'] ?? null),
            Read::nonEmpty($raw['zone_id'] ?? null),
            Json::unmark($raw)
        );
    }
}
