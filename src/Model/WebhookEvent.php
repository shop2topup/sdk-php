<?php

declare(strict_types=1);

namespace Shop2Topup\Model;

/**
 * A verified webhook delivery. Top-up orders send one event per unit delivered (order.completed) or refunded
 * (order.refunded); gift-card orders send one when the order settles (order.refunded also for a partly delivered
 * order, status partial, with the delivered codes in $order->codes). $order->status is always the whole order's status.
 */
final class WebhookEvent
{
    public const ORDER_COMPLETED = 'order.completed';
    public const ORDER_REFUNDED = 'order.refunded';
    public const TEST = 'webhook.test';

    /**
     * @param string               $type    order.completed, order.refunded, webhook.test, or a newer event name
     * @param \DateTimeImmutable   $sentAt  the body's timestamp (UTC)
     * @param Order|null           $order   the order (its status is the whole order's status) for order.* events; null for webhook.test
     * @param string|null          $message data.message of a test event
     * @param array<string, mixed> $raw     the parsed body
     */
    public function __construct(
        public readonly string $type,
        public readonly \DateTimeImmutable $sentAt,
        public readonly ?Order $order,
        public readonly ?string $message,
        public readonly array $raw
    ) {
    }
}
