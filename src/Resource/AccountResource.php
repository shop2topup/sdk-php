<?php

declare(strict_types=1);

namespace Shop2Topup\Resource;

use Shop2Topup\Internal\Http;
use Shop2Topup\Internal\Json;
use Shop2Topup\Model\Account;
use Shop2Topup\Shop2TopupException;

/** $client->account */
final class AccountResource
{
    /** @internal */
    public function __construct(private readonly Http $http)
    {
    }

    /**
     * The account email and wallet balance. Limit: 60 calls a minute.
     *
     * @throws Shop2TopupException
     */
    public function get(): Account
    {
        $res = $this->http->request('GET', '/account');
        $acc = $res['body']['account'] ?? null;
        if (!Json::isRecord($acc)) {
            throw $this->http->shapeError($res['text'], 'no `account` object');
        }
        // §10.18: a missing or non-money wallet is UNEXPECTED_RESPONSE, never a made-up zero.
        $account = Account::fromApi($acc);
        if ($account === null) {
            throw $this->http->shapeError($res['text'], 'no money value at `account.wallet`');
        }
        return $account;
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return [];
    }
}
