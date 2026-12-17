# AGENTS.md — shop2topup/sdk (PHP)

Instructions for AI coding tools that write PHP with this SDK (plain PHP, Laravel, Symfony, WordPress / WooCommerce). Follow every rule; each one prevents a real loss.

## Rules

1. **The key stays on the server.** Read it from the environment or server-side config (`getenv('SHOP2TOPUP_API_KEY')`, Laravel `config()`, a `define()` in `wp-config.php`). Never hard-code it, never print it, never send it to JavaScript, a mobile app, a log or the database in clear. `new Shop2Topup\Client()` with no argument reads `SHOP2TOPUP_API_KEY` itself.
2. **Money is a string.** Prices, balances and charges are six-decimal strings (`"0.950000"`). Never `(float)`, `floatval()`, `+ 0`, `round()` or `number_format()` them. Store them as `DECIMAL(18,6)` / text; compute with `bcmath` (`bcadd`, `bcmul` with scale 6) or integer micro-units.
3. **Store the orderId before `buy`.** `$orderId = Shop2Topup\Client::newOrderId();` save it with your own order row, then `$s2t->orders->buy(orderId: $orderId, ...)`. On a timeout or any doubt, call `buy` again with the **same** `orderId`: it can never charge twice and returns the existing order (`$order->alreadyExisted === true`). **Retrying with the same orderId is always safe; make a new orderId only when `$e->orderMayExist()` is false.** A refusal such as `PRICE_INCREASED` that comes after a lost answer inside one `buy()` is thrown with `orderMayExist()` true (the SDK first reads the order and returns it if it exists): keep the same id. **`orderMayExist()` speaks only for the call that raised it.** After a crash or a restart, resume with the saved id: read it first (`$s2t->orders->get($savedId)`). Found: that is your order. `ORDER_NOT_FOUND`: call `buy` again with the same saved id. Never switch to a new id for that purchase just because a resumed call was refused (`PRICE_INCREASED`, `OUT_OF_STOCK`...): such a refusal does not prove the earlier attempt made no order.
4. **Pass the price you showed as `expectedPrice`.** Take it from `$s2t->catalog->price($packId)->price` only (the exact price), never from the list's `$pack->price` (a guide). Keep that exact string with the cart line and send it unchanged. Never fetch a fresh price just before `buy` to fill it: that defeats the guard. `PRICE_INCREASED` means: show `$e->currentPrice` and ask the buyer again.
5. **Build forms from `catalog->fields($categoryId)`.** Never hard-code `player_id` / `zone_id` per game. Send `fields` keyed by `$field->name`; for select types offer only `$field->options`. An empty array means no input (every gift-card category): buy with `fields: []`.
6. **Show the player name before payment** for top-ups: `$s2t->players->check(packId: ..., playerId: ...)->playerName` when `needed` is true. `needed === false` is a pass, not an error. Gift-card packs (`$pack->type === 'voucher'`) skip `players->check()`. `PLAYER_CHECK_UNAVAILABLE` does NOT mean the id is wrong.
7. **Never poll faster than the SDK.** Use `orders->wait()` (2 s, then every 20 s) / `orders->waitMany()` (2 s, then every 30 s, 50 ids per call) or webhooks. The API allows 3 reads per minute per order and 2 batch or list calls per minute; past 100 ids `getMany()` waits for that limit between its own calls (about a minute per extra 100). Do not wrap SDK calls in your own retry loop: the SDK already retries what is safe. **In WordPress use WP-Cron or Action Scheduler for polling, never a loop or `wait()` inside a page or REST request.**
8. **Webhooks.** (a) **Setup check:** when the URL is saved in the panel we first send an unsigned check: header `X-Shop2Topup-Event: webhook.test` (`$_SERVER['HTTP_X_SHOP2TOPUP_EVENT']`, WordPress `$request->get_header('x_shop2topup_event')`), body `{"event":"webhook.test","timestamp":"…"}`, no signature header. Answer it 2xx within 10 s and do nothing else, or the panel refuses the URL; the webhook secret is created only after it passes, and every save makes a new secret. (b) **Verify everything else on the raw body string:** `file_get_contents('php://input')`, Laravel `$request->getContent()`, WordPress `$request->get_body()`, PSR-7 `(string) $request->getBody()`; any array or object is refused (`WEBHOOK_SIGNATURE_INVALID`). Never `json_decode` then `json_encode` before `Shop2Topup\Webhook::verify()`. Signature header: `$_SERVER['HTTP_X_SHOP2TOPUP_SIGNATURE']`; in a WordPress REST callback `$request->get_header('x_shop2topup_signature')`. (c) **Save before 2xx:** save the new status first (one quick write, idempotent on `order->id` + `status`), then answer 2xx within 10 s, then slow work (emails, delivery). A 2xx ends the tries; an error answer makes us try again. In WordPress, answer 500 when `as_enqueue_async_action()` returns 0 (nothing queued). (d) **Retries:** a delivery without a 2xx within 10 s is sent again 30 s later and then 1 min after that (3 tries; each with the current status, a fresh timestamp and a new signature); a message still waiting 1 h after it was queued is dropped. So the same message can arrive more than once, and a long outage loses it: keep the scheduled `getMany()`. (e) **Events:** top-ups send one message per unit delivered (`order.completed`) or refunded (`order.refunded`); gift-card orders send one message when the order settles (`order.completed` when every code is delivered, `order.refunded` when refunded or partly delivered, status `partial`, the delivered codes in `$event->order->codes`). Update from `$event->order->status` (the whole order), forward only. To replay a recorded message in a test: `tolerance: 0` (turns the age check off) or `now:` the message's time; never in production.
9. **Branch on `$e->action` (or `$e->code`), never on `$e->getMessage()`.** Unknown codes still carry an action string.
10. **A failed top-up stays `pending` until it is refunded automatically** (from under an hour to several hours). There is no "failed" status: money is either delivered or back in your wallet. `pending` is not failure. `WAIT_TIMEOUT` is not failure either: the order still exists; check it later.
11. All durations are **seconds** (`timeout`, `pollInterval`, `firstPollDelay`, `maxRetryWait`, `tolerance`, `$e->retryAfter`).
12. Gift-card codes are cash: store them encrypted, show them only to the buyer who paid. When an order is `completed`, all its codes are in `$order->codes`. On `partial`, gift cards from stock have their delivered codes in `$order->codes`; packs delivered per unit (top-ups, and some gift-card packs) have them in each unit's `codes`. Collect from both; do not decide from the pack type.
13. PHP **8.2+**. A JSON number with decimals in any `raw` array or in `$e->details` is its exact text, a **string** (`"0.950001"`); never cast it to float.
14. An injected PSR-18 client must be configured **not to follow redirects** (e.g. Symfony HttpClient `['max_redirects' => 0]`); the SDK refuses any 3xx it sees.

## Methods

```php
use Shop2Topup\Client;
use Shop2Topup\Shop2TopupException;
use Shop2Topup\ErrorCode;
use Shop2Topup\Webhook;

new Client(?string $apiKey = null, array $options = [])
//   options: baseUrl, timeout (30), maxRetries (2), maxRetryWait (30), catalogCache (300), catalogCacheDir, webhookSecret, userAgent,
//            transport (callable or PSR-18 client), requestFactory, streamFactory (PSR-17), clock, sleep
Client::newOrderId(): string                         // random UUID v4
Client::VERSION                                      // '1.1.0'

$s2t->account->get(): Model\Account                  // ->email, ->balance (string)

$s2t->catalog->games(?string $locale = null, bool $withImages = false): list<Model\Game>
$s2t->catalog->categories(?int $gameId = null, ?string $locale = null, bool $withImages = false): list<Model\Category>   // ->regionNote = who can order (match the player before picking); $locale has no effect here
$s2t->catalog->packs(?int $categoryId = null, ?string $locale = null, bool $withImages = false): list<Model\Pack>   // $locale and $withImages have no effect on packs
$s2t->catalog->price(int $packId): Model\PackPrice  // ->price: the exact string to show and send as expectedPrice
$s2t->catalog->fields(int $categoryId): list<Model\Field>   // [] = no input needed (gift cards)
$s2t->catalog->find(string $text, ?string $type = null): list<Model\Pack>   // $type 'topup' | 'voucher'
// games, categories, packs, find: lists kept 5 min (catalogCache) in a private temp folder shared by your pages, so call them freely; price is always live

$s2t->players->check(int $packId, string|int $playerId, array $fields = []): Model\PlayerCheck

$s2t->orders->buy(int $packId, int $quantity = 1, string $expectedPrice, array $fields = [], ?string $orderId = null): Model\Order
$s2t->orders->get(string $orderId): Model\Order
$s2t->orders->getMany(array $orderIds): Model\OrderBatch            // ->orders, ->notFound; 50 per call, waits between calls past 100 ids
$s2t->orders->list(?string $status = null, string|DateTimeInterface|null $from = null,
                   string|DateTimeInterface|null $to = null, ?int $page = null, ?int $limit = null): Model\OrderPage
$s2t->orders->listAll(same filters): Generator<Model\Order>          // foreach, 100 per page; list/listAll leave out rows without an order id
$s2t->orders->wait(string $orderId, $timeout = 600, $pollInterval = 20, ?callable $onUpdate = null,
                   $firstPollDelay = 2): Model\Order                 // throws WAIT_TIMEOUT ($e->order); may end one read after $timeout
$s2t->orders->waitMany(array $orderIds, $timeout = 600, $pollInterval = 30, ?callable $onUpdate = null,
                       $firstPollDelay = 2): Model\WaitManyResult    // ->finished, ->pending, ->notFound, ->unchecked; never throws on timeout

$s2t->webhooks->verify(string $rawBody, $signatureHeader, ?string $secret = null, $tolerance = 300, $now = null): Model\WebhookEvent
Webhook::verify(string $rawBody, $signatureHeader, ?string $secret, $tolerance = 300, $now = null): Model\WebhookEvent   // no client needed; tolerance 0 = no age check (tests only)
```

Call with named arguments, as above: `buy(orderId: $id, packId: $p, quantity: 1, expectedPrice: $price, fields: [...])`. `expectedPrice` has no usable default: leaving it out throws `MISSING_EXPECTED_PRICE`.

Models (`Shop2Topup\Model\*`, read-only public properties; every one except the result wrappers also has `raw`, the server array):

- `Pack { id, name, description, imageUrl, categoryId, categoryName, type ('topup'|'voucher'), inStock, price (?string), pricesLocked }`
- `PackPrice { packId, packName, price, listPrice, discount, inStock, at (?DateTimeImmutable) }`
- `Field { name, type ('text'|'number'|'single_select'|'multi_select'), placeholder, options (list<string>) }`
- `PlayerCheck { needed, playerId, playerName, region, zoneId }`
- `Order { id, status ('pending'|'completed'|'refunded'|'partial'), isFinished, playerId, playerName, packName, quantity, charged, currency, createdAt, finishedAt, codes (list<Code>), units (list<Unit>), summary (?OrderSummary {total, completed, pending, refunded}), alreadyExisted }`
- `Code { code, serial, expiresAt }`, `Unit { n, status, playerId, playerName, amount, createdAt, finishedAt, codes }`
- `WebhookEvent { type, sentAt (DateTimeImmutable), order (?Order), message }`

Errors: `Shop2TopupException` (extends `RuntimeException`) with read-only `code`, `message`, `action`, `retryable`, `retryAfter`, `status`, `details` (array), `orderId`, `order`, `raw`, `availableQuantity`, `currentPrice`, `expectedPrice`; methods `is($code)`, `isInsufficientBalance()`, `isPlayerNotFound()`, `isOutOfStock()`, `isPriceIncreased()`, `isRateLimited()`, `orderMayExist()` (true after a transport error, timeout, unexpected answer, 5xx, `DUPLICATE_ORDER`, `CHECK_ORDER`, and a `buy()` refusal after a lost answer; it speaks only for the call that raised it). Actions: `FIX_INPUT`, `RETRY_SOON`, `RETRY_LATER`, `TOP_UP`, `CHOOSE_OTHER`, `CONTACT_SUPPORT`, `CHECK_ORDER`, `NONE` (kept as sent; treat an unknown one like `CONTACT_SUPPORT`). `SIGN_IN` is not sent by the reseller API: a wrong, missing or replaced key is `INVALID_API_KEY` / `MISSING_API_KEY` (HTTP 401) with `FIX_INPUT`. Every `buy()` exception carries `orderId`. Any 3xx is `UNEXPECTED_RESPONSE`, never retried. Bad options throw `InvalidArgumentException`.

Common codes (`ErrorCode::*`): `INSUFFICIENT_BALANCE` (TOP_UP) · `PRICE_INCREASED` (`currentPrice` is null while your prices are hidden) · `OUT_OF_STOCK` (not enough stock for this quantity right now; there may be fewer) / `INSUFFICIENT_STOCK` (some packs only: fewer left than asked, `availableQuantity`) · `INVALID_API_KEY` (FIX_INPUT: check the key) · `PLAYER_NOT_FOUND` · `REGION_MISMATCH` (CHOOSE_OTHER, `details['player_region']`) · `MISSING_REQUIRED_FIELD` (`details['field']`) · `RELOAD_REQUIRED` (TOP_UP: prices locked) · `PLAYER_CHECK_UNAVAILABLE` · `RATE_LIMIT_EXCEEDED` (per-minute buckets; on `players->check()` the daily quota per account and pack) · `WAIT_TIMEOUT` (CHECK_ORDER) · SDK-made: `CONNECTION_ERROR`, `TIMEOUT`, `UNEXPECTED_RESPONSE`, `MISSING_EXPECTED_PRICE`, `INVALID_UUID_FORMAT`, `INVALID_QUANTITY`, `INVALID_API_KEY_FORMAT`, `WEBHOOK_*`.

## Recipes

### Waiting pattern

1. Right after `buy`, wait a short while in the worker: `$s2t->orders->wait($order->id, timeout: 120)`. Gift cards and most top-ups finish here.
2. `WAIT_TIMEOUT` is not a failure: mark your order "processing" and stop waiting in this process.
3. Let the webhook (`order.completed` / `order.refunded`) update the order when it arrives.
4. Back-up for missed webhooks: a scheduled job (cron, a queue schedule, WP-Cron or Action Scheduler in WordPress) calls `$s2t->orders->getMany($ids)` for orders still pending in your database (50 ids per call; past 100 ids it waits for the 2-a-minute limit), no more than every few minutes. A failed top-up stays pending until its automatic refund (from under an hour to several hours).

```php
try {
    $final = $s2t->orders->wait($order->id, timeout: 120);
    $db->setStatus($shopOrderId, mapStatus($final->status), allCodes($final));
} catch (Shop2Topup\Shop2TopupException $e) {
    if ($e->code !== 'WAIT_TIMEOUT') {
        throw $e;
    }
    $db->setStatus($shopOrderId, 'processing');     // webhook or the scheduled getMany() finishes it
}
```

### Plain-PHP webhook receiver

```php
<?php
require __DIR__ . '/vendor/autoload.php';

// The unsigned setup check sent when the URL is saved in the panel: answer 2xx, do nothing else.
if (($_SERVER['HTTP_X_SHOP2TOPUP_EVENT'] ?? '') === 'webhook.test' && empty($_SERVER['HTTP_X_SHOP2TOPUP_SIGNATURE'])) {
    http_response_code(200);
    exit;
}
$raw = file_get_contents('php://input');                       // raw bytes, never re-encoded
try {
    $event = Shop2Topup\Webhook::verify($raw, $_SERVER['HTTP_X_SHOP2TOPUP_SIGNATURE'] ?? null,
                                        secret: getenv('SHOP2TOPUP_WEBHOOK_SECRET'));
} catch (Shop2Topup\Shop2TopupException $e) {
    http_response_code(400);
    exit;
}
if ($event->order !== null) {
    // 1. Save first: quick and idempotent (the same message can arrive more than once). Never answer 2xx before
    //    this: a 2xx ends our tries, an error answer makes us try again.
    if (!$db->updateStatusOnce($event->order->id, $event->order->status)) {
        http_response_code(500);
        exit;
    }
}
http_response_code(200);                                        // 2. then answer
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();
}
// 3. slow work (emails, delivery) only after answering
```

### WordPress REST webhook route

```php
add_action('rest_api_init', function () {
    register_rest_route('shop2topup/v1', '/webhook', [
        'methods' => 'POST',
        'permission_callback' => '__return_true',               // the signature is the authentication
        'callback' => function (WP_REST_Request $request) {
            // The unsigned setup check sent when the URL is saved in the panel: answer 2xx, do nothing else.
            if ($request->get_header('x_shop2topup_event') === 'webhook.test'
                && (string) $request->get_header('x_shop2topup_signature') === '') {
                return new WP_REST_Response(['ok' => true], 200);
            }
            try {
                $event = Shop2Topup\Webhook::verify(
                    $request->get_body(),                        // raw body string
                    $request->get_header('x_shop2topup_signature'),
                    secret: SHOP2TOPUP_WEBHOOK_SECRET,
                );
            } catch (Shop2Topup\Shop2TopupException $e) {
                return new WP_REST_Response(['error' => $e->code], 400);
            }
            if ($event->order) {
                $saved = shop2topup_mark_order($event->order->id, $event->order->status);           // save first (quick)
                $queued = $saved ? as_enqueue_async_action('shop2topup_notify_buyer', [$event->order->id]) : 0;   // slow work later
                if ((int) $queued === 0) {
                    return new WP_REST_Response(['error' => 'not saved'], 500);   // nothing queued: we try again
                }
            }
            return new WP_REST_Response(['ok' => true], 200);
        },
    ]);
});
```

### Background job: buy and wait (CLI worker, queue job, Action Scheduler action)

```php
use Shop2Topup\Client;
use Shop2Topup\Shop2TopupException;

$s2t = new Client();                                           // reads SHOP2TOPUP_API_KEY

function fulfil(array $shopOrder, Client $s2t, Db $db): void
{
    $resumed = !empty($shopOrder['s2t_order_id']);              // an earlier run (before a crash or restart) may have sent this id
    if (!$resumed) {
        $shopOrder['s2t_order_id'] = Client::newOrderId();
        $db->save($shopOrder);                                  // persist BEFORE buying
    }
    try {
        $order = null;
        if ($resumed) {
            try {
                $order = $s2t->orders->get($shopOrder['s2t_order_id']);   // read first: found = your order, charged once
            } catch (Shop2TopupException $e) {
                if ($e->code !== 'ORDER_NOT_FOUND') {
                    throw $e;                                   // could not read it: try again later, same id
                }
            }
        }
        $order ??= $s2t->orders->buy(                           // new purchase, or ORDER_NOT_FOUND: the SAME saved id
            orderId: $shopOrder['s2t_order_id'],                // same id on every run of this job
            packId: (int) $shopOrder['pack_id'],
            quantity: (int) $shopOrder['quantity'],
            expectedPrice: $shopOrder['shown_price'],           // "0.950000", exactly what the buyer saw
            fields: $shopOrder['fields'],                       // ['player_id' => '123456789', ...]
        );
        $final = $order->isFinished ? $order : $s2t->orders->wait($order->id, timeout: 900);
        $db->setStatus($shopOrder['id'], mapStatus($final->status), allCodes($final));
    } catch (Shop2TopupException $e) {
        if ($e->code === 'WAIT_TIMEOUT') {
            $db->setStatus($shopOrder['id'], 'processing');     // check again later
            return;
        }
        if ($e->orderMayExist() || $e->retryable) {
            throw $e;                                           // let the queue retry: same s2t_order_id
        }
        if ($resumed) {
            // A resumed buy() was refused (PRICE_INCREASED, OUT_OF_STOCK...): that does not prove the earlier attempt
            // made no order. Keep the SAME id: hold the order and read it again later.
            $db->setStatus($shopOrder['id'], 'on_hold', [], $e->code);
            return;
        }
        $db->setStatus($shopOrder['id'], 'failed', [], $e->code);   // first run refused, nothing charged: FIX_INPUT, TOP_UP...
    }
}

/**
 * Every delivered code: the order's own codes plus each unit's codes (on partial, packs delivered per unit have theirs
 * only in their units), each once.
 *
 * @return list<string>
 */
function allCodes(Shop2Topup\Model\Order $order): array
{
    $codes = array_map(fn ($c) => $c->code, $order->codes);
    foreach ($order->units as $unit) {
        foreach ($unit->codes as $c) {
            $codes[] = $c->code;
        }
    }
    return array_values(array_unique($codes));
}
```

### WordPress: poll pending orders with WP-Cron (never in a page request)

```php
add_action('shop2topup_check_pending', function () {
    $s2t = new Shop2Topup\Client(SHOP2TOPUP_API_KEY);
    $ids = my_pending_shop2topup_order_ids(50);                 // from your own table
    if ($ids === []) {
        return;
    }
    $batch = $s2t->orders->getMany($ids);                       // one call for up to 50 orders
    foreach ($batch->orders as $order) {
        if ($order->isFinished) {
            my_update_order($order->id, $order->status, allCodes($order));   // codes from the order and its units
        }
    }
});
if (!wp_next_scheduled('shop2topup_check_pending')) {
    wp_schedule_event(time(), 'hourly', 'shop2topup_check_pending');   // or Action Scheduler every few minutes
}
```

### Map order statuses to your shop (WooCommerce: processing / completed / refunded)

```php
function mapStatus(string $status): string
{
    return match ($status) {
        'completed' => 'completed',     // everything delivered (gift codes in $order->codes)
        // Part refunded to your wallet: deliver allCodes($order), refund the buyer the rest (with units: the amount of
        // the refunded units; gift cards without units: the codes not delivered).
        'partial'   => 'partial',
        'refunded'  => 'refunded',      // nothing delivered, wallet refunded: refund the buyer
        default     => 'processing',    // pending (a failed top-up stays pending until its automatic refund) or newer
    };
}
```

### Show a pack with its live price and form

```php
$price  = $s2t->catalog->price($pack->id);        // keep $price->price (string) with the cart line: it is the expectedPrice
$fields = $pack->type === 'voucher' ? [] : $s2t->catalog->fields($pack->categoryId);
// One input per field (select types: $field->options). Then players->check() for top-ups, show playerName.
```

More: [README.md](README.md), the guide [GUIDE.md](GUIDE.md), the [FAQ](FAQ.md), [llms.txt](llms.txt), [examples/](examples/).
