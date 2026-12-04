<?php

declare(strict_types=1);

namespace Shop2Topup;

use Shop2Topup\Internal\Json;
use Shop2Topup\Internal\Money;
use Shop2Topup\Model\Order;

/**
 * The one exception type of the SDK. Branch on $e->action (or $e->code for the codes you care about),
 * never on $e->message.
 *
 * Every field is read-only and readable as a property or with a getter:
 *
 * @property-read string               $code              Server error.code, or an SDK code (see ErrorCode). Unknown server codes pass through unchanged. Same as getCode().
 * @property-read string               $message           Human text; never branch on it. Same as getMessage().
 * @property-read string               $action            FIX_INPUT, RETRY_SOON, RETRY_LATER, TOP_UP, CHOOSE_OTHER, CONTACT_SUPPORT, CHECK_ORDER, NONE, or a newer string (kept as sent). SIGN_IN is in the list of actions but the reseller API does not send it: a bad or replaced key is INVALID_API_KEY / MISSING_API_KEY (HTTP 401, FIX_INPUT).
 * @property-read bool                 $retryable         true when the same request may succeed later.
 * @property-read int|float|null       $retryAfter        Seconds to wait before trying again, or null.
 * @property-read int                  $status            HTTP status; 0 for a transport error or an error made before any request.
 * @property-read array<string, mixed> $details           error.details merged with the other keys inside error (quota fields, max_quantity, player_region...). Always an array.
 *                                                         Numbers with decimals or an exponent are their exact text (strings such as "0.950000"); integers are ints.
 * @property-read string|null          $orderId           The order id, on errors of orders->buy(), ->get() and ->wait().
 * @property-read Order|null           $order             The last order seen, on WAIT_TIMEOUT.
 * @property-read mixed                $raw               The parsed error body, or null.
 * @property-read int|null             $availableQuantity On INSUFFICIENT_STOCK: units that can be ordered now (details.max_quantity), else null.
 * @property-read string|null          $currentPrice      On PRICE_INCREASED: the live unit price (six-decimal string), else null.
 * @property-read string|null          $expectedPrice     On PRICE_INCREASED: the price you sent, else null.
 */
class Shop2TopupException extends \RuntimeException implements \JsonSerializable
{
    private string $action;
    private bool $retryable;
    private int|float|null $retryAfter;
    private int $status;
    /** @var array<string, mixed> */
    private array $details;
    private ?string $orderId;
    private ?Order $order;
    private mixed $raw;
    private bool $orderMayExistForced = false;

    /**
     * @param array<string, mixed> $details
     */
    public function __construct(
        string $code,
        string $message,
        string $action,
        bool $retryable,
        int|float|null $retryAfter = null,
        int $status = 0,
        array $details = [],
        ?string $orderId = null,
        ?Order $order = null,
        mixed $raw = null
    ) {
        parent::__construct($message);
        // Exception::$code is an untyped protected property: like PDOException, this one holds a string.
        $this->code = $code;
        $this->action = $action;
        $this->retryable = $retryable;
        $this->retryAfter = $retryAfter;
        $this->status = $status;
        $this->details = $details;
        $this->orderId = $orderId;
        $this->order = $order;
        $this->raw = $raw;
    }

    // ---- read-only properties ----------------------------------------------------------------

    public function __get(string $name): mixed
    {
        switch ($name) {
            case 'code':
                return (string) $this->code;
            case 'message':
                return $this->message;
            case 'action':
                return $this->action;
            case 'retryable':
                return $this->retryable;
            case 'retryAfter':
                return $this->retryAfter;
            case 'status':
                return $this->status;
            case 'details':
                return $this->details;
            case 'orderId':
                return $this->orderId;
            case 'order':
                return $this->order;
            case 'raw':
                return $this->raw;
            case 'availableQuantity':
                return $this->getAvailableQuantity();
            case 'currentPrice':
                return $this->getCurrentPrice();
            case 'expectedPrice':
                return $this->getExpectedPrice();
        }
        trigger_error('Undefined property: ' . static::class . '::$' . $name, E_USER_WARNING);
        return null;
    }

    public function __isset(string $name): bool
    {
        return in_array($name, ['code', 'message', 'action', 'retryable', 'retryAfter', 'status', 'details', 'orderId', 'order', 'raw', 'availableQuantity', 'currentPrice', 'expectedPrice'], true)
            && $this->__get($name) !== null;
    }

    /**
     * @return never
     */
    public function __set(string $name, mixed $value): void
    {
        throw new \Error('Cannot modify readonly property ' . static::class . '::$' . $name);
    }

    // ---- getters -------------------------------------------------------------------------------

    public function getAction(): string
    {
        return $this->action;
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }

    public function getRetryAfter(): int|float|null
    {
        return $this->retryAfter;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    /** @return array<string, mixed> */
    public function getDetails(): array
    {
        return $this->details;
    }

    public function getOrderId(): ?string
    {
        return $this->orderId;
    }

    public function getOrder(): ?Order
    {
        return $this->order;
    }

    public function getRaw(): mixed
    {
        return $this->raw;
    }

    // ---- helpers -------------------------------------------------------------------------------

    /** true when $code equals the given code. */
    public function is(string $code): bool
    {
        return (string) $this->code === $code;
    }

    /** The wallet is too low (INSUFFICIENT_BALANCE): reload it. */
    public function isInsufficientBalance(): bool
    {
        return $this->is(ErrorCode::INSUFFICIENT_BALANCE);
    }

    /** The game confirmed the player id does not exist (PLAYER_NOT_FOUND). */
    public function isPlayerNotFound(): bool
    {
        return $this->is(ErrorCode::PLAYER_NOT_FOUND);
    }

    /** OUT_OF_STOCK or INSUFFICIENT_STOCK (see availableQuantity). */
    public function isOutOfStock(): bool
    {
        return $this->is(ErrorCode::OUT_OF_STOCK) || $this->is(ErrorCode::INSUFFICIENT_STOCK);
    }

    /** The live price is above your expectedPrice (PRICE_INCREASED); see currentPrice / expectedPrice. */
    public function isPriceIncreased(): bool
    {
        return $this->is(ErrorCode::PRICE_INCREASED);
    }

    /** RATE_LIMIT_EXCEEDED (a per-minute bucket or the daily player-check quota). */
    public function isRateLimited(): bool
    {
        return $this->is(ErrorCode::RATE_LIMIT_EXCEEDED);
    }

    /**
     * true when the call may have reached the server and created an order: a transport error, TIMEOUT,
     * UNEXPECTED_RESPONSE, any 5xx, DUPLICATE_ORDER, or action CHECK_ORDER. false for a server 4xx refusal (other than
     * DUPLICATE_ORDER) and for local refusals made before sending. Inside orders->buy() it is also forced true for an
     * error of the read after DUPLICATE_ORDER, and for a refusal that came after an attempt with an uncertain outcome
     * when the order could not be read (the first attempt may still be committing).
     *
     * It speaks only for the call that raised it. Retrying orders->buy() with the same orderId is always safe; make a new
     * orderId only when this is false. After a crash or restart, read the saved id first (orders->get()): a resumed buy()
     * can be refused (PRICE_INCREASED, OUT_OF_STOCK...) with this false even though the earlier attempt made the order,
     * because the server checks price and stock before the id.
     */
    public function orderMayExist(): bool
    {
        if ($this->orderMayExistForced || $this->is(ErrorCode::DUPLICATE_ORDER) || $this->action === 'CHECK_ORDER') {
            return true;
        }
        if ($this->is(ErrorCode::CONNECTION_ERROR) || $this->is(ErrorCode::TIMEOUT) || $this->is(ErrorCode::UNEXPECTED_RESPONSE)) {
            return true;
        }
        return $this->status >= 500;
    }

    /** On INSUFFICIENT_STOCK: how many units can be ordered right now (details.max_quantity), else null. */
    public function getAvailableQuantity(): ?int
    {
        $v = $this->details['max_quantity'] ?? null;
        if (is_int($v)) {
            return $v;
        }
        if (is_float($v) && is_finite($v) && floor($v) === $v) {
            return (int) $v;
        }
        if (is_string($v)) {
            // A JSON number with a '.' or an exponent arrives as its exact text ("5.0", "5e0"): read it with the exact
            // number parser, whole values only (no float on the way).
            return Money::wholeNumber($v);
        }
        return null;
    }

    /** On PRICE_INCREASED: the live unit price (six-decimal string), else null. */
    public function getCurrentPrice(): ?string
    {
        return Money::from($this->details['current_unit_price'] ?? null);
    }

    /** On PRICE_INCREASED: the price you sent as expectedPrice, else null. */
    public function getExpectedPrice(): ?string
    {
        return Money::from($this->details['expected_unit_price'] ?? null);
    }

    // ---- output: never the key, never the call arguments ---------------------------------------

    public function __toString(): string
    {
        $lines = [static::class . ' [' . $this->code . '] ' . $this->message, 'in ' . $this->getFile() . ':' . $this->getLine()];
        foreach ($this->getTrace() as $i => $frame) {
            $where = isset($frame['file']) ? $frame['file'] . '(' . ($frame['line'] ?? 0) . ')' : '[internal function]';
            $fn = ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'];
            $lines[] = '#' . $i . ' ' . $where . ': ' . $fn . '()';
        }
        return implode("\n", $lines);
    }

    /** @return array<string, mixed> */
    public function __debugInfo(): array
    {
        return $this->jsonSerialize() + ['file' => $this->getFile(), 'line' => $this->getLine()];
    }

    /** @return array<string, mixed> */
    public function jsonSerialize(): array
    {
        return [
            'code' => (string) $this->code,
            'message' => $this->message,
            'action' => $this->action,
            'retryable' => $this->retryable,
            'retryAfter' => $this->retryAfter,
            'status' => $this->status,
            'details' => $this->details,
            'orderId' => $this->orderId,
            'order' => $this->order === null ? null : ['id' => $this->order->id, 'status' => $this->order->status],
            'raw' => $this->raw,
        ];
    }

    // ---- SDK internals -------------------------------------------------------------------------

    /**
     * @internal Sets the order id on an error raised inside orders->buy() / ->get() / ->wait().
     */
    public function attachOrderId(?string $orderId): void
    {
        $this->orderId = $orderId;
    }

    /**
     * @internal orders->buy() got DUPLICATE_ORDER and then could not read the order (the server said it exists), or
     * a refusal after an uncertain attempt with no order found (§10.17): orderMayExist() is true whatever the error.
     */
    public function markOrderMayExist(): void
    {
        $this->orderMayExistForced = true;
    }

    /**
     * @internal An SDK-made error, with action and retryable from the catalog.
     *
     * @param array{retryAfter?: int|float|null, status?: int, details?: array<string, mixed>, orderId?: ?string, order?: ?Order, raw?: mixed} $extra
     */
    public static function sdk(string $code, string $message, array $extra = []): self
    {
        $entry = ErrorCode::entry($code);
        return new self(
            $code,
            $message,
            $entry['action'] ?? 'CONTACT_SUPPORT',
            $entry['retryable'] ?? false,
            $extra['retryAfter'] ?? null,
            $extra['status'] ?? 0,
            $extra['details'] ?? [],
            $extra['orderId'] ?? null,
            $extra['order'] ?? null,
            $extra['raw'] ?? null
        );
    }

    /**
     * @internal The error for a server body {success:false, error:{...}}, or null when the body does not have that shape.
     *
     * @param mixed $body the decoded body (numbers may be marked, see Internal\Json)
     */
    public static function fromBody(mixed $body, int $status, int|float|null $headerRetryAfter): ?self
    {
        if (!Json::isRecord($body) || !Json::isRecord($body['error'] ?? null)) {
            return null;
        }
        $e = $body['error'];
        $code = $e['code'] ?? null;
        if (!is_string($code) || $code === '') {
            return null;
        }
        $entry = ErrorCode::entry($code);

        $details = [];
        foreach ($e as $k => $v) {
            if (!in_array($k, ['code', 'message', 'action', 'retryable', 'retry_after', 'details'], true)) {
                $details[$k] = $v;
            }
        }
        $inner = $e['details'] ?? null;
        if (Json::isRecord($inner)) {
            foreach ($inner as $k => $v) {
                $details[$k] = $v;
            }
        } elseif ($inner !== null) {
            $details['details'] = $inner;
        }

        $action = is_string($e['action'] ?? null) && $e['action'] !== ''
            ? $e['action']
            : ($entry['action'] ?? ($status >= 500 ? 'RETRY_LATER' : 'CONTACT_SUPPORT'));
        $retryable = is_bool($e['retryable'] ?? null) ? $e['retryable'] : ($entry['retryable'] ?? ($status >= 500));
        $bodyRetryAfter = self::seconds($e['retry_after'] ?? null);
        $message = is_string($e['message'] ?? null) && $e['message'] !== '' ? $e['message'] : $code;

        return new self(
            $code,
            $message,
            $action,
            $retryable,
            $bodyRetryAfter ?? $headerRetryAfter,
            $status,
            Json::unmark($details),
            null,
            null,
            Json::unmark($body)
        );
    }

    /**
     * @internal A non-negative number of seconds, or null.
     */
    public static function seconds(mixed $v): int|float|null
    {
        if (Json::isMarked($v)) {
            $v = Json::markedText($v);
        }
        if (is_int($v)) {
            return $v >= 0 ? $v : null;
        }
        if (is_float($v)) {
            return is_finite($v) && $v >= 0 ? $v : null;
        }
        if (is_string($v) && preg_match('/^\d+(\.\d+)?$/D', trim($v)) === 1) {
            $t = trim($v);
            return str_contains($t, '.') ? (float) $t : (int) $t;
        }
        return null;
    }
}
