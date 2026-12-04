<?php

declare(strict_types=1);

namespace Shop2Topup\Resource;

use Shop2Topup\Internal\Fields;
use Shop2Topup\Internal\Http;
use Shop2Topup\Internal\Json;
use Shop2Topup\Model\PlayerCheck;
use Shop2Topup\Shop2TopupException;

/** $client->players: show the player name to the buyer before payment. */
final class PlayersResource
{
    /** @internal */
    public function __construct(private readonly Http $http)
    {
    }

    /**
     * Checks the player for a pack. needed = false means this pack needs no check (a success).
     * Limit: a daily quota per account and pack; check once and remember the answer for the checkout.
     * A check never creates an order, but its exceptions carry orderMayExist() like any other call (true for a
     * transport error or a 5xx such as PLAYER_CHECK_UNAVAILABLE): it says nothing about your orders.
     *
     * @param array<string, scalar|null> $fields extra fields from catalog->fields($categoryId) (zone_id, server...)
     *
     * @throws Shop2TopupException PLAYER_NOT_FOUND, REGION_MISMATCH, PLAYER_CHECK_UNAVAILABLE, RATE_LIMIT_EXCEEDED (daily quota)...
     */
    public function check(int $packId, string|int $playerId, array $fields = []): PlayerCheck
    {
        $player = (string) $playerId;
        $payload = Fields::toStrings($fields);
        $payload['sub_category_id'] = $packId;
        $payload['player_id'] = $player;
        $res = $this->http->request('POST', '/player/validate', [], Fields::encode($payload));
        $data = $res['body']['data'] ?? null;
        if (!Json::isRecord($data)) {
            throw $this->http->shapeError($res['text'], 'no `data` object');
        }
        return PlayerCheck::fromApi($data, $player);
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return [];
    }
}
