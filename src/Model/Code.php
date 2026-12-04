<?php

declare(strict_types=1);

namespace Shop2Topup\Model;

use Shop2Topup\Internal\Json;
use Shop2Topup\Internal\Read;
use Shop2Topup\Internal\Time;

/** A gift-card code. Treat it like cash: store it encrypted, show it only to the buyer. */
final class Code
{
    /**
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public readonly string $code,
        public readonly ?string $serial,
        public readonly ?\DateTimeImmutable $expiresAt,
        public readonly array $raw
    ) {
    }

    /**
     * @internal null when the item is not a code
     */
    public static function fromApi(mixed $raw): ?self
    {
        if (is_string($raw) && !Json::isMarked($raw)) {
            return new self($raw, null, null, ['code' => $raw]);
        }
        if (!Json::isRecord($raw)) {
            return null;
        }
        $code = Read::str($raw['code'] ?? null);
        if ($code === null) {
            return null;
        }
        return new self(
            $code,
            Read::nonEmpty($raw['serial_number'] ?? null),
            Time::parse($raw['expiry_date'] ?? null),
            Json::unmark($raw)
        );
    }

    /**
     * @internal
     * @return list<Code>
     */
    public static function listFromApi(mixed $v): array
    {
        if (!Json::isList($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $item) {
            $c = self::fromApi($item);
            if ($c !== null) {
                $out[] = $c;
            }
        }
        return $out;
    }
}
