<?php

declare(strict_types=1);

namespace Shop2Topup\Model;

use Shop2Topup\Internal\Json;
use Shop2Topup\Internal\Money;
use Shop2Topup\Internal\Read;
use Shop2Topup\Internal\Time;

/** An order. `pending` until every unit is delivered or refunded; then `completed`, `refunded` or `partial`. */
final class Order
{
    public const PENDING = 'pending';
    public const COMPLETED = 'completed';
    public const REFUNDED = 'refunded';
    public const PARTIAL = 'partial';

    /**
     * @param string               $id             your order id (UUID)
     * @param string               $status         pending, completed, refunded or partial (or a newer status)
     * @param bool                 $isFinished     status is not pending
     * @param string|null          $charged        total debited from the wallet, six-decimal string
     * @param list<Code>           $codes          gift-card codes (empty for top-ups and in orders->list()). When the order is completed, all
     *                                             its codes are here. On partial, gift cards from stock have their delivered codes here; packs
     *                                             delivered per unit (top-ups, and some gift-card packs) have them in each unit's codes.
     *                                             Collect from both; do not decide from the pack type.
     * @param list<Unit>           $units          per-unit breakdown (from orders->get()): top-ups and packs delivered per unit; empty for gift
     *                                             cards from stock. On partial, the refunded amount is the sum of the refunded units' amount.
     * @param bool                 $alreadyExisted true when orders->buy() found the order already created (same orderId): you were charged once
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public readonly string $id,
        public readonly string $status,
        public readonly bool $isFinished,
        public readonly ?string $playerId,
        public readonly ?string $playerName,
        public readonly ?string $packName,
        public readonly int $quantity,
        public readonly ?string $charged,
        public readonly string $currency,
        public readonly ?\DateTimeImmutable $createdAt,
        public readonly ?\DateTimeImmutable $finishedAt,
        public readonly array $codes,
        public readonly array $units,
        public readonly ?OrderSummary $summary,
        public readonly bool $alreadyExisted,
        public readonly array $raw
    ) {
    }

    /**
     * @internal true when the object looks like an order (an order_id string and a status string)
     *
     * @phpstan-assert-if-true array<string, mixed> $v
     */
    public static function looksLikeOrder(mixed $v): bool
    {
        return Json::isRecord($v) && Read::str($v['order_id'] ?? null) !== null && Read::str($v['status'] ?? null) !== null;
    }

    /**
     * @internal
     * @param array<string, mixed> $raw
     */
    public static function fromApi(array $raw): self
    {
        $status = Read::str($raw['status'] ?? null) ?? self::PENDING;
        $units = [];
        foreach (Read::records($raw['sub_transactions'] ?? null) as $u) {
            $units[] = Unit::fromApi($u);
        }
        $summary = $raw['sub_transaction_summary'] ?? null;
        return new self(
            Read::str($raw['order_id'] ?? null) ?? '',
            $status,
            $status !== self::PENDING,
            Read::nonEmpty($raw['player_id'] ?? null),
            Read::nonEmpty($raw['player_name'] ?? null),
            Read::str($raw['subcategory_name'] ?? null),
            Read::int($raw['quantity'] ?? null, 1),
            Money::from($raw['charged_amount'] ?? null),
            Read::str($raw['currency'] ?? null) ?? 'USD',
            Time::parse($raw['created_at'] ?? null),
            Time::parse($raw['completed_at'] ?? null),
            Code::listFromApi($raw['vouchers'] ?? null),
            $units,
            Json::isRecord($summary) && $summary !== [] ? OrderSummary::fromApi($summary) : null,
            false,
            Json::unmark($raw)
        );
    }

    /** @internal The same order, marked as found by orders->buy() (same orderId already used). */
    public function withAlreadyExisted(): self
    {
        return new self(
            $this->id,
            $this->status,
            $this->isFinished,
            $this->playerId,
            $this->playerName,
            $this->packName,
            $this->quantity,
            $this->charged,
            $this->currency,
            $this->createdAt,
            $this->finishedAt,
            $this->codes,
            $this->units,
            $this->summary,
            true,
            $this->raw
        );
    }

    /** @internal A short text that changes when the status, units or codes change (drives onUpdate). */
    public function fingerprint(): string
    {
        $s = $this->summary;
        $unitStatuses = [];
        foreach ($this->units as $u) {
            $unitStatuses[] = $u->status;
        }
        return implode('|', [
            $this->status,
            $s !== null ? $s->total . '/' . $s->completed . '/' . $s->pending . '/' . $s->refunded : '-',
            implode(',', $unitStatuses),
            (string) count($this->codes),
        ]);
    }
}
