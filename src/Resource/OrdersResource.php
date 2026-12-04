<?php

declare(strict_types=1);

namespace Shop2Topup\Resource;

use Shop2Topup\ErrorCode;
use Shop2Topup\Internal\Fields;
use Shop2Topup\Internal\Http;
use Shop2Topup\Internal\Json;
use Shop2Topup\Internal\Money;
use Shop2Topup\Internal\Read;
use Shop2Topup\Internal\Time;
use Shop2Topup\Internal\Uuid;
use Shop2Topup\Model\Order;
use Shop2Topup\Model\OrderBatch;
use Shop2Topup\Model\OrderPage;
use Shop2Topup\Model\WaitManyResult;
use Shop2Topup\Shop2TopupException;

/** $client->orders: buy, read, list and wait for orders. */
final class OrdersResource
{
    private const BATCH_SIZE = 50;

    /** @internal */
    public function __construct(private readonly Http $http)
    {
    }

    /**
     * Places an order (debits the wallet) and returns it, normally `pending`. Does not wait: call wait().
     *
     * Safe to retry: every attempt sends the same order_id and the same body bytes; when the server already has the
     * order (DUPLICATE_ORDER), the existing order comes back with alreadyExisted = true. No second charge, ever.
     * When an attempt's answer was lost (timeout, transport error, 5xx) and a later attempt is refused (e.g.
     * PRICE_INCREASED), buy() reads the order: if the first attempt made it, it comes back with alreadyExisted = true;
     * otherwise the refusal is thrown with orderMayExist() true.
     *
     * @param int                        $packId        pack->id
     * @param int                        $quantity      integer ≥ 1
     * @param string                     $expectedPrice required: the exact six-decimal price string from catalog->price($packId)->price
     *                                                  that you showed your buyer, sent unchanged as the price guard. Never the
     *                                                  pack list's pack->price: it is a browsing guide and can be rounded.
     *                                                  A higher live price → PRICE_INCREASED, nothing charged. Never a float.
     * @param array<string, scalar|null> $fields        field_name => value from catalog->fields($categoryId); [] for gift cards
     * @param string|null                $orderId       your order id (UUID): make it with Client::newOrderId() and save it in your
     *                                                  database BEFORE calling buy(); reuse it on any retry. Default: a new UUID v4.
     *
     * @throws Shop2TopupException MISSING_EXPECTED_PRICE, INVALID_QUANTITY, INVALID_UUID_FORMAT, INVALID_PARAMETER_FORMAT (local, no request made),
     *                             or a server error (INSUFFICIENT_BALANCE, PRICE_INCREASED, OUT_OF_STOCK...) with $e->orderId set
     */
    public function buy(
        int $packId,
        mixed $quantity = 1,
        mixed $expectedPrice = null,
        array $fields = [],
        mixed $orderId = null
    ): Order {
        $errId = is_string($orderId) ? $orderId : null;

        if (!Money::isDecimalString($expectedPrice)) {
            if ($expectedPrice === null) {
                $why = 'expectedPrice is required';
            } elseif (is_float($expectedPrice) || is_int($expectedPrice)) {
                $why = 'expectedPrice must be a string, not a number (money is never a float)';
            } else {
                $why = 'expectedPrice must be a decimal string such as "0.950000"';
            }
            throw Shop2TopupException::sdk(
                ErrorCode::MISSING_EXPECTED_PRICE,
                $why . ': pass the exact six-decimal price you showed your buyer, e.g. $client->catalog->price($packId)->price.',
                ['orderId' => $errId]
            );
        }
        if (!is_int($quantity) || $quantity < 1) {
            throw Shop2TopupException::sdk(ErrorCode::INVALID_QUANTITY, 'quantity must be an integer ≥ 1.', ['orderId' => $errId]);
        }
        if ($orderId !== null && !Uuid::isValid($orderId)) {
            throw Shop2TopupException::sdk(
                ErrorCode::INVALID_UUID_FORMAT,
                'orderId must be a UUID (xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx).',
                ['orderId' => $errId]
            );
        }
        try {
            $requirements = Fields::toStrings($fields);
        } catch (Shop2TopupException $e) {
            $e->attachOrderId($errId);
            throw $e;
        }

        // Made once, before the first attempt; every attempt sends these exact bytes.
        /** @var string $id */
        $id = $orderId ?? Uuid::v4();
        try {
            $body = Fields::encode([
                'order_id' => $id,
                'sub_category_id' => $packId,
                'quantity' => $quantity,
                'requirements' => $requirements,
                'expected_unit_price' => $expectedPrice,
            ]);
        } catch (\JsonException $e) {
            // A field value that cannot be JSON (e.g. legacy-encoded, invalid UTF-8): a local refusal, nothing sent
            // (status 0, orderMayExist() false), carrying the id buy() would have used.
            throw Shop2TopupException::sdk(
                ErrorCode::INVALID_PARAMETER_FORMAT,
                'fields could not be encoded as JSON (' . $e->getMessage() . '): send UTF-8 text.',
                ['orderId' => $id]
            );
        }

        $sawUncertain = false;
        try {
            $res = $this->http->request('POST', '/orders/create', [], $body, true, $sawUncertain);
        } catch (Shop2TopupException $e) {
            $e->attachOrderId($id);
            if ($e->is(ErrorCode::DUPLICATE_ORDER)) {
                // Same id already used: an earlier attempt (or the caller's earlier call) created it. Read it.
                try {
                    return $this->get($id)->withAlreadyExisted();
                } catch (Shop2TopupException $readError) {
                    // The read failed (even with a 4xx): the server just said the order exists.
                    $readError->attachOrderId($id);
                    $readError->markOrderMayExist();
                    throw $readError;
                }
            }
            if ($sawUncertain && !Http::isUncertain($e)) {
                // §10.17: an earlier attempt's answer was lost, and the server checks price, player and stock BEFORE
                // its duplicate check, so this refusal can hide the order that earlier attempt made. Read it.
                try {
                    return $this->get($id)->withAlreadyExisted();
                } catch (\Exception) {
                    // Not found, or the read failed: the earlier attempt may still be committing.
                    $e->markOrderMayExist();
                    throw $e;
                }
            }
            throw $e;
        }

        $outer = $res['body']['data'] ?? null;
        $raw = null;
        if (Json::isRecord($outer) && Order::looksLikeOrder($outer['data'] ?? null)) {
            $raw = $outer['data'];
        } elseif (Order::looksLikeOrder($outer)) {
            $raw = $outer;
        }
        if ($raw === null) {
            $err = $this->http->shapeError($res['text'], 'no order at `data.data`; the order may exist: read it with orders->get($orderId)');
            $err->attachOrderId($id);
            throw $err;
        }
        return Order::fromApi($raw);
    }

    /**
     * One order with its units and codes. Limit: 3 reads a minute per order (a short 429 wait is absorbed).
     *
     * @throws Shop2TopupException INVALID_UUID_FORMAT (local), ORDER_NOT_FOUND... with $e->orderId set
     */
    public function get(string $orderId): Order
    {
        return $this->fetchOne($orderId, true);
    }

    private function fetchOne(string $orderId, bool $retry429): Order
    {
        if (!Uuid::isValid($orderId)) {
            throw Shop2TopupException::sdk(ErrorCode::INVALID_UUID_FORMAT, 'orderId must be a UUID.', ['orderId' => $orderId]);
        }
        try {
            $res = $this->http->request('GET', '/orders/' . rawurlencode($orderId), [], null, $retry429);
            $data = $res['body']['data'] ?? null;
            if (!Order::looksLikeOrder($data)) {
                throw $this->http->shapeError($res['text'], 'no order at `data`');
            }
            return Order::fromApi($data);
        } catch (Shop2TopupException $e) {
            $e->attachOrderId($orderId);
            throw $e;
        }
    }

    /**
     * Many orders at once (50 per call; the SDK splits). Unknown ids come back in notFound. Limit: 2 calls a minute.
     * The first call follows the normal retry rules; after it, a 429 between calls sleeps retryAfter (any length, even
     * above maxRetryWait) and sends the same ids again, like listAll between pages: more than 100 ids take about a
     * minute per extra 100. Runs in the calling process: in WordPress, call it from WP-Cron / Action Scheduler.
     *
     * @param list<string> $orderIds
     *
     * @throws Shop2TopupException
     */
    public function getMany(array $orderIds): OrderBatch
    {
        return $this->fetchMany($orderIds, true);
    }

    /**
     * @param array<mixed> $orderIds
     */
    private function fetchMany(array $orderIds, bool $retry429): OrderBatch
    {
        self::checkIds($orderIds);
        $orders = [];
        $notFound = [];
        foreach (array_chunk($orderIds, self::BATCH_SIZE) as $n => $chunk) {
            $later = $n > 0;
            while (true) {
                try {
                    $res = $this->http->request('POST', '/orders/batch', [], Fields::encode(['order_ids' => $chunk]), $retry429 && !$later);
                    break;
                } catch (Shop2TopupException $e) {
                    // SDK_CONTRACT.md §10.20: a 429 between chunks never ends getMany; send the same chunk again.
                    if ($later && $e->getStatus() === 429) {
                        $this->http->sleep(max(1.0, (float) ($e->getRetryAfter() ?? 30)));
                        continue;
                    }
                    throw $e;
                }
            }
            $data = $res['body']['data'] ?? null;
            if (!Json::isRecord($data) || !Json::isList($data['orders'] ?? null)) {
                throw $this->http->shapeError($res['text'], 'no `data.orders` array');
            }
            foreach ($data['orders'] as $o) {
                if (Order::looksLikeOrder($o)) {
                    $orders[] = Order::fromApi($o);
                }
            }
            if (Json::isList($data['not_found'] ?? null)) {
                foreach ($data['not_found'] as $id) {
                    if (is_string($id)) {
                        $notFound[] = $id;
                    }
                }
            }
        }
        return new OrderBatch($orders, $notFound);
    }

    /**
     * One page of your orders, newest first (no codes in this view). Limit: 2 calls a minute.
     * Rows without an order id (prepaid-code purchases, not orders) are left out of ->orders; page, limit, total and
     * totalPages are the server's and still count them.
     *
     * @param string|null                    $status pending, completed, refunded or partial
     * @param string|\DateTimeInterface|null $from   created at or after (ISO string or a date)
     * @param string|\DateTimeInterface|null $to     created at or before
     * @param int|null                       $page   1-based (default 1)
     * @param int|null                       $limit  1–100 (server default 50)
     *
     * @throws Shop2TopupException
     */
    public function list(
        ?string $status = null,
        string|\DateTimeInterface|null $from = null,
        string|\DateTimeInterface|null $to = null,
        ?int $page = null,
        ?int $limit = null
    ): OrderPage {
        return $this->fetchPage($status, $from, $to, $page, $limit, true)[0];
    }

    /**
     * @return array{0: OrderPage, 1: int} the page and the number of rows the server sent (before rows without an
     *                                     order id were left out), so listAll knows when the server's list has ended
     */
    private function fetchPage(
        ?string $status,
        string|\DateTimeInterface|null $from,
        string|\DateTimeInterface|null $to,
        ?int $page,
        ?int $limit,
        bool $retry429
    ): array {
        $res = $this->http->request('GET', '/orders', [
            'page' => $page,
            'limit' => $limit,
            'status' => $status,
            'created_after' => $from instanceof \DateTimeInterface ? Time::iso($from) : $from,
            'created_before' => $to instanceof \DateTimeInterface ? Time::iso($to) : $to,
        ], null, $retry429);
        $data = $res['body']['data'] ?? null;
        if (!Json::isRecord($data) || !Json::isList($data['orders'] ?? null)) {
            throw $this->http->shapeError($res['text'], 'no `data.orders` array');
        }
        $orders = [];
        foreach ($data['orders'] as $o) {
            // SDK_CONTRACT.md §10.20: an empty order_id is a prepaid-code purchase, not an order.
            if (Order::looksLikeOrder($o) && $o['order_id'] !== '') {
                $orders[] = Order::fromApi($o);
            }
        }
        $rows = count($data['orders']);
        $pg = Json::isRecord($data['pagination'] ?? null) ? $data['pagination'] : [];
        return [new OrderPage(
            $orders,
            Read::int($pg['page'] ?? null, $page ?? 1),
            Read::int($pg['limit'] ?? null, $limit ?? $rows),
            Read::int($pg['total'] ?? null, $rows),
            Read::int($pg['totalPages'] ?? null, 1)
        ), $rows];
    }

    /**
     * Every order matching the filters, page after page (100 per page unless $limit is given), as a lazy Generator:
     *
     *     foreach ($client->orders->listAll(status: 'completed') as $order) { ... }
     *
     * The list limit is 2 calls a minute: a 429 here sleeps retryAfter and goes on. Rows without an order id
     * (prepaid-code purchases) are left out, as in list().
     *
     * @return \Generator<int, Order, mixed, void>
     * @throws Shop2TopupException
     */
    public function listAll(
        ?string $status = null,
        string|\DateTimeInterface|null $from = null,
        string|\DateTimeInterface|null $to = null,
        ?int $page = null,
        ?int $limit = null
    ): \Generator {
        $current = $page ?? 1;
        $size = $limit ?? 100;
        while (true) {
            try {
                [$result, $rows] = $this->fetchPage($status, $from, $to, $current, $size, false);
            } catch (Shop2TopupException $e) {
                if ($e->getStatus() === 429) {
                    $this->http->sleep(max(1.0, (float) ($e->getRetryAfter() ?? 30)));
                    continue;
                }
                throw $e;
            }
            foreach ($result->orders as $order) {
                yield $order;
            }
            // End on the server's rows, not on the orders kept: a page of prepaid-code rows only is not the end.
            if ($rows === 0 || $current >= $result->totalPages) {
                return;
            }
            $current++;
        }
    }

    /**
     * Polls one order until it is completed, refunded or partial.
     * First check after $firstPollDelay (default 2 s), then every $pollInterval (default 20 s); a 429 sleeps
     * retryAfter and never ends the wait. On timeout (default 600 s) throws WAIT_TIMEOUT with $e->order = the last
     * order seen: the order is not lost, check it later. The last check can end a little after the timeout (one read,
     * bounded by that read's own timeout). Runs in the calling process: in WordPress, call it from WP-Cron / Action
     * Scheduler, never from a page request.
     *
     * @param int|float|null              $timeout        seconds (default 600)
     * @param int|float|null              $pollInterval   seconds between checks (minimum 1; default 20)
     * @param callable(Order): void|null  $onUpdate       called on the first read and each time the status or unit counts change
     * @param int|float|null              $firstPollDelay seconds before the first check (default 2; 0 = at once)
     *
     * @throws Shop2TopupException WAIT_TIMEOUT (action CHECK_ORDER), or the read's error with $e->orderId set
     */
    public function wait(
        string $orderId,
        int|float|null $timeout = null,
        int|float|null $pollInterval = null,
        ?callable $onUpdate = null,
        int|float|null $firstPollDelay = null
    ): Order {
        $timeoutSeconds = self::seconds('timeout', $timeout, 600, true);
        $poll = max(1.0, self::seconds('pollInterval', $pollInterval, 20, false));
        $first = self::seconds('firstPollDelay', $firstPollDelay, 2, true);
        if (!Uuid::isValid($orderId)) {
            throw Shop2TopupException::sdk(ErrorCode::INVALID_UUID_FORMAT, 'orderId must be a UUID.', ['orderId' => $orderId]);
        }
        $deadline = $this->http->now() + $timeoutSeconds;
        $last = null;
        $lastPrint = '';
        $delay = $first;
        while (true) {
            $remaining = $deadline - $this->http->now();
            if ($remaining <= 0) {
                break;
            }
            $this->http->sleep(min($delay, $remaining));
            try {
                $order = $this->fetchOne($orderId, false);
            } catch (Shop2TopupException $e) {
                if ($e->getStatus() === 429) {
                    if ($this->retryAfterPassesDeadline($e, $deadline)) {
                        break; // the next allowed read is after the deadline: WAIT_TIMEOUT now, no extra read
                    }
                    $delay = max(1.0, (float) ($e->getRetryAfter() ?? $poll));
                    continue;
                }
                throw $e;
            }
            $last = $order;
            $print = $order->fingerprint();
            if ($print !== $lastPrint) {
                $lastPrint = $print;
                if ($onUpdate !== null) {
                    $onUpdate($order);
                }
            }
            if ($order->isFinished) {
                return $order;
            }
            $delay = $poll;
        }
        throw Shop2TopupException::sdk(
            ErrorCode::WAIT_TIMEOUT,
            sprintf(
                'Order is still %s after %s s. It is not lost: check it later with orders->get($orderId) or wait for its webhook.',
                $last !== null ? $last->status : 'not read',
                self::num($timeoutSeconds)
            ),
            ['orderId' => $orderId, 'order' => $last]
        );
    }

    /**
     * Polls many orders with orders/batch (50 ids per call, one call per tick) until none is pending or the timeout
     * (default 600 s) comes. First check after $firstPollDelay (default 2 s), then every $pollInterval (default 30 s).
     * Never throws on timeout: unfinished orders are in ->pending, ids never read in ->unchecked.
     *
     * @param list<string>               $orderIds
     * @param callable(Order): void|null $onUpdate
     * @param int|float|null             $firstPollDelay seconds before the first check (default 2; 0 = at once)
     *
     * @throws Shop2TopupException a non-429 error of the batch call
     */
    public function waitMany(
        array $orderIds,
        int|float|null $timeout = null,
        int|float|null $pollInterval = null,
        ?callable $onUpdate = null,
        int|float|null $firstPollDelay = null
    ): WaitManyResult {
        self::checkIds($orderIds);
        $timeoutSeconds = self::seconds('timeout', $timeout, 600, true);
        $poll = max(1.0, self::seconds('pollInterval', $pollInterval, 30, false));
        $first = self::seconds('firstPollDelay', $firstPollDelay, 2, true);
        $deadline = $this->http->now() + $timeoutSeconds;

        /** @var list<string> $pending */
        $pending = array_values(array_unique($orderIds));
        $finished = [];
        $notFound = [];
        /** @var array<string, Order> $lastSeen */
        $lastSeen = [];
        $prints = [];
        $cursor = 0;
        $delay = $first;

        while ($pending !== []) {
            $remaining = $deadline - $this->http->now();
            if ($remaining <= 0) {
                break;
            }
            $this->http->sleep(min($delay, $remaining));
            if ($cursor >= count($pending)) {
                $cursor = 0;
            }
            $chunk = array_slice($pending, $cursor, self::BATCH_SIZE);
            try {
                $result = $this->fetchMany($chunk, false);
            } catch (Shop2TopupException $e) {
                if ($e->getStatus() === 429) {
                    if ($this->retryAfterPassesDeadline($e, $deadline)) {
                        break; // the next allowed call is after the deadline: return what we have, no extra call
                    }
                    $delay = max(1.0, (float) ($e->getRetryAfter() ?? $poll));
                    continue;
                }
                throw $e;
            }
            $delay = $poll;
            $done = [];
            foreach ($result->orders as $order) {
                if (!in_array($order->id, $chunk, true)) {
                    continue;
                }
                $lastSeen[$order->id] = $order;
                $print = $order->fingerprint();
                if (($prints[$order->id] ?? null) !== $print) {
                    $prints[$order->id] = $print;
                    if ($onUpdate !== null) {
                        $onUpdate($order);
                    }
                }
                if ($order->isFinished) {
                    $finished[] = $order;
                    $done[$order->id] = true;
                }
            }
            foreach ($result->notFound as $id) {
                if (in_array($id, $chunk, true) && !isset($done[$id])) {
                    $notFound[] = $id;
                    $done[$id] = true;
                }
            }
            $kept = 0;
            foreach ($chunk as $id) {
                if (!isset($done[$id])) {
                    $kept++;
                }
            }
            $pending = array_values(array_filter($pending, static fn (string $id): bool => !isset($done[$id])));
            $cursor += $kept;
        }

        $stillPending = [];
        $unchecked = [];
        foreach ($pending as $id) {
            if (isset($lastSeen[$id])) {
                $stillPending[] = $lastSeen[$id];
            } else {
                $unchecked[] = $id;
            }
        }
        return new WaitManyResult($finished, $stillPending, $notFound, $unchecked);
    }

    /** The server's Retry-After on a 429 reaches the wait's deadline: no read is allowed before it (§10.18). */
    private function retryAfterPassesDeadline(Shop2TopupException $e, float $deadline): bool
    {
        $retryAfter = $e->getRetryAfter();
        return $retryAfter !== null && $this->http->now() + $retryAfter >= $deadline;
    }

    /**
     * @param array<mixed> $orderIds
     * @phpstan-assert list<string> $orderIds
     */
    private static function checkIds(array $orderIds): void
    {
        foreach ($orderIds as $id) {
            if (!is_string($id)) {
                throw Shop2TopupException::sdk(ErrorCode::INVALID_ORDER_IDS_FORMAT, 'orderIds must be an array of order id strings.');
            }
        }
    }

    private static function seconds(string $name, int|float|null $v, float $default, bool $allowZero): float
    {
        if ($v === null) {
            return $default;
        }
        if (!is_finite((float) $v) || $v < 0 || (!$allowZero && $v == 0)) {
            throw new \InvalidArgumentException(sprintf('Shop2Topup: %s must be a %s number of seconds.', $name, $allowZero ? 'non-negative' : 'positive'));
        }
        return (float) $v;
    }

    private static function num(float $v): string
    {
        return rtrim(rtrim(sprintf('%.3F', $v), '0'), '.');
    }

    /** @return array<string, string> */
    public function __debugInfo(): array
    {
        return [];
    }
}
