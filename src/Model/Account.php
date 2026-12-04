<?php

declare(strict_types=1);

namespace Shop2Topup\Model;

use Shop2Topup\Internal\Json;
use Shop2Topup\Internal\Money;
use Shop2Topup\Internal\Read;

/** account->get(): the account email and wallet balance. */
final class Account
{
    /**
     * @param string               $balance wallet balance, six-decimal USD string ("1250.500000"); never cast it to float
     * @param array<string, mixed> $raw     the server object, untouched
     */
    public function __construct(
        public readonly string $email,
        public readonly string $balance,
        public readonly array $raw
    ) {
    }

    /**
     * @internal null when the answer has no money value at `wallet` (§10.18: never a made-up zero balance).
     * @param array<string, mixed> $raw
     */
    public static function fromApi(array $raw): ?self
    {
        $balance = Money::from($raw['wallet'] ?? null);
        if ($balance === null) {
            return null;
        }
        return new self(Read::str($raw['email'] ?? null) ?? '', $balance, Json::unmark($raw));
    }
}
