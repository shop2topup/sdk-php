# Shop2Topup PHP SDK

[![Packagist](https://img.shields.io/packagist/v/shop2topup/sdk)](https://packagist.org/packages/shop2topup/sdk) [![license: MIT](https://img.shields.io/badge/license-MIT-blue)](https://github.com/shop2topup/sdk-php/blob/main/LICENSE)

**Docs:** [PHP SDK page](https://shop2topup.com/en/reseller-api/docs/sdk-php) · [Integration guide](https://shop2topup.com/en/reseller-api/docs/sdk-guide) · [FAQ](https://shop2topup.com/en/reseller-api/docs/sdk-faq) · [Build with AI](https://shop2topup.com/en/reseller-api/docs/build-with-ai) · [API reference](https://shop2topup.com/en/reseller-api/docs)

Official PHP SDK for the Shop2Topup Reseller API: sell game top-ups and gift cards from your own shop, app, bot or WordPress / WooCommerce site, paid from your Shop2Topup wallet.

- PHP 8.2 to 8.6, **no dependencies**: only `ext-curl` and `ext-json` (works on ordinary shared and WordPress hosting).
- Any PSR-18 HTTP client can replace the built-in curl transport; none is required.
- Money is always a six-decimal **string** (`"0.950000"`), never a float. Times are `DateTimeImmutable` in UTC.
- Safe retries: a purchase can never be charged twice.

The flow, the rules and the FAQ are the same for every SDK: [integration guide](https://github.com/shop2topup/sdk-php/blob/main/GUIDE.md), [FAQ](https://github.com/shop2topup/sdk-php/blob/main/FAQ.md). AI coding tools: read [AGENTS.md](https://github.com/shop2topup/sdk-php/blob/main/AGENTS.md). The full error list: [error-catalog.json](https://github.com/shop2topup/sdk-php/blob/main/spec/error-catalog.json).

## Install

```bash
composer require shop2topup/sdk
```

Server-side only: the key spends your wallet. Keep it in an environment variable (`SHOP2TOPUP_API_KEY`) or your secret store, never in a browser, a mobile app, a public repository or a log.

## Quick start

```php
<?php
require __DIR__ . '/vendor/autoload.php';

$s2t = new Shop2Topup\Client(getenv('SHOP2TOPUP_API_KEY'));

$games      = $s2t->catalog->games();
$categories = $s2t->catalog->categories(gameId: $games[0]->id);
$packs      = $s2t->catalog->packs(categoryId: $categories[0]->id);
$fields     = $s2t->catalog->fields($categories[0]->id);     // build your form from this ([] = no input needed)
$packId     = $packs[0]->id;

$price  = $s2t->catalog->price($packId);                     // show $price->price to the buyer
$player = $s2t->players->check(packId: $packId, playerId: '123456789');   // top-ups: show $player->playerName
$orderId = Shop2Topup\Client::newOrderId();                  // save it in your DB first
$order = $s2t->orders->buy(orderId: $orderId, packId: $packId, quantity: 1,
                           expectedPrice: $price->price, fields: ['player_id' => '123456789']);
$done  = $s2t->orders->wait($order->id);                     // completed | refunded | partial
```

`new Shop2Topup\Client()` with no key reads `SHOP2TOPUP_API_KEY` itself.

### Gift cards

A pack with `$pack->type === 'voucher'` is a gift card: skip `players->check()`, buy with `fields: []`, and read the codes from the finished order:

```php
$done = $s2t->orders->wait($order->id);
foreach ($done->codes as $code) {
    echo $code->code, ' ', $code->serial, "\n";   // treat codes like cash
}
```

When an order is `completed`, all its codes are in `$order->codes`. On `partial`, gift cards from stock have their delivered codes in `$order->codes`; packs delivered per unit (top-ups, and some gift-card packs) have them in each unit's codes (`$order->units[$i]->codes`). Collect from both; do not decide from the pack type.

How much came back on `partial`: for orders with units, the sum of `amount` over the units with status `refunded`. Gift-card orders without units: the codes not delivered (quantity minus delivered codes) were refunded to your wallet; the order shows no itemised amount.

## Never pay twice

`orderId` is a UUID **you** choose; one `orderId` can make one order, ever.

1. Make the id (`Shop2Topup\Client::newOrderId()`) and save it with your own order **before** calling `buy()`.
2. Call `buy()` with it. Network errors and server errors are retried by the SDK with the same id and the same body.
3. If `buy()` throws with `$e->orderMayExist()` true, call `buy()` again later with the **same saved id**. If the first call went through, you get that order back with `$order->alreadyExisted === true` and no second charge.
4. After a crash or a restart, resume with the saved id: **read it first** (`$s2t->orders->get($savedId)`). Found: that is your order (charged once). `ORDER_NOT_FOUND`: call `buy()` again with the same saved id. (The server checks price and stock before it checks the id, so a resumed `buy()` can be refused, for example with `PRICE_INCREASED`, even though the first order exists. Hence: read first.)

**Retrying with the same `orderId` is always safe; make a new `orderId` only when `$e->orderMayExist()` is false.** `orderMayExist()` speaks only for **the call that raised it**. Never switch to a new id for a purchase just because a resumed call was refused (`PRICE_INCREASED`, `OUT_OF_STOCK`...): such a refusal does not prove the earlier attempt made no order; `orders->get()` decides.

Inside one `buy()` call, when an attempt's answer was lost (timeout, network error, 5xx) and the retry is then refused (for example `PRICE_INCREASED` or `OUT_OF_STOCK`: the server checks price and stock before it checks the id), the first attempt may have made the order. `buy()` then reads it: found → you get it with `alreadyExisted === true`; not found → the refusal is thrown with `orderMayExist()` true, so keep the same id. Every exception from `buy()` carries `$e->orderId`.

## Price guard

`expectedPrice` is required: pass the exact string you showed your buyer, taken from `$s2t->catalog->price($packId)->price` (the pack list's `$pack->price` is a guide only). If our price went up since, the order is refused with `PRICE_INCREASED` and nothing is charged; `$e->currentPrice` is the new price to show (null while your account's prices are hidden). The SDK never fetches a price to fill this in for you. A float is refused (`MISSING_EXPECTED_PRICE`): money is never a float.

## Errors

Every refusal is one exception, `Shop2Topup\Shop2TopupException`. Branch on `$e->action` (or `$e->code` for the codes you care about), never on the message.

```php
use Shop2Topup\Shop2TopupException;

try {
    $order = $s2t->orders->buy(orderId: $orderId, packId: $packId, quantity: 1,
                               expectedPrice: $shownPrice, fields: $fields);
} catch (Shop2TopupException $e) {
    switch ($e->action) {
        case 'FIX_INPUT':       // wrong field, quantity or player id ($e->details['field']); INVALID_API_KEY: check your key
            break;
        case 'TOP_UP':          // INSUFFICIENT_BALANCE or RELOAD_REQUIRED: reload your wallet
            break;
        case 'CHOOSE_OTHER':    // REGION_MISMATCH...: offer another pack ($e->details['player_region'])
            break;
        case 'RETRY_SOON':      // the SDK already retried; try again after $e->retryAfter seconds
        case 'RETRY_LATER':     // temporarily unavailable (stock, check service down): try later
            break;
        case 'CHECK_ORDER':     // the order may exist: $s2t->orders->get($orderId) before anything else
            break;
        case 'CONTACT_SUPPORT':
        default:                // a newer action: treat as "do not retry automatically"
            break;
    }
    if ($e->isPriceIncreased()) {
        $newPrice = $e->currentPrice;            // show it, ask the buyer again
    }
    if ($e->orderMayExist()) {
        // keep the SAME $orderId for the next attempt
    }
}
```

| Property / method | Meaning |
|---|---|
| `$e->code` (`getCode()`) | `INSUFFICIENT_BALANCE`, `PRICE_INCREASED`, ... (constants in `Shop2Topup\ErrorCode`); unknown server codes pass through |
| `$e->action` | `FIX_INPUT`, `RETRY_SOON`, `RETRY_LATER`, `TOP_UP`, `CHOOSE_OTHER`, `CONTACT_SUPPORT`, `CHECK_ORDER`, `NONE` (or a newer string, kept as sent). A wrong, missing or replaced key is `INVALID_API_KEY` / `MISSING_API_KEY` (HTTP 401) with `FIX_INPUT`; `SIGN_IN` is in the list of actions but the reseller API does not send it |
| `$e->retryable`, `$e->retryAfter` | may succeed later; seconds to wait, or null |
| `$e->status` | HTTP status, 0 for a transport error or a local refusal |
| `$e->details` | always an array: `field`, `max_quantity`, `player_region`, quota fields... |
| `$e->orderId`, `$e->order` | on `buy` / `get` / `wait` errors; the last order seen on `WAIT_TIMEOUT` |
| `$e->raw` | the parsed error body |
| `is($code)`, `isInsufficientBalance()`, `isPlayerNotFound()`, `isOutOfStock()`, `isPriceIncreased()`, `isRateLimited()` | shortcuts |
| `$e->currentPrice`, `$e->expectedPrice`, `$e->availableQuantity` | on `PRICE_INCREASED` / `INSUFFICIENT_STOCK` |
| `orderMayExist()` | true when the order may have been created (transport error, timeout, unexpected answer, 5xx, `DUPLICATE_ORDER`, `CHECK_ORDER`, and a `buy()` refusal after a lost answer); it speaks only for the call that raised it |

In `$e->details`, `$e->raw` and every model's `raw` array, a JSON number with decimals or an exponent is kept as its **exact text, a string** (`"0.950001"`), never a float; whole numbers stay `int`.

`OUT_OF_STOCK` means not enough stock for this quantity right now (there may be fewer); `INSUFFICIENT_STOCK` (some packs only) means fewer left than asked, with `$e->availableQuantity`.

Bad options (an unknown option name, a negative timeout...) throw `InvalidArgumentException`, not `Shop2TopupException`.

## Waiting for orders

- `$s2t->orders->wait($orderId)` checks after 2 s, then every 20 s (the API allows 3 checks a minute per order) and returns the finished order. Default limit 600 s, then `WAIT_TIMEOUT` with the last seen order in `$e->order`; the order is not lost. The last check can end a little after the limit (one read).
- `$s2t->orders->waitMany($ids)` uses one call for up to 50 orders; it returns `finished`, `pending`, `notFound`, `unchecked` and never throws on timeout.
- `$s2t->orders->getMany($ids)` takes any number of ids, 50 per call; past 100 ids it waits for the API's limit (2 calls a minute) between its own calls, so 300 ids take about 2 minutes (run it from a cron or a queue).
- `list()` / `listAll()` leave out rows without an order id (prepaid-code purchases, not orders); `total` and the page numbers are the server's and still count them.
- A 429 never ends a wait (the SDK sleeps what the server asks), unless that wait reaches past your `timeout`: then `wait()` throws `WAIT_TIMEOUT` (and `waitMany()` returns) at once, with no extra request.
- A failed top-up stays `pending` until it is refunded automatically; this can take from under an hour to several hours. There is no "failed" status: money is either delivered or back in your wallet.
- `wait()` blocks the PHP process. In WordPress, never call it from a page or REST request: re-check pending orders from WP-Cron or Action Scheduler with `getMany()`, and use webhooks.

```php
foreach ($s2t->orders->listAll(status: 'completed', from: '2026-12-01T00:00:00Z') as $order) {
    // a lazy Generator: pages are fetched as you iterate (100 per page)
}
```

## Webhooks

**Events.** Top-up orders: one message per unit delivered (`order.completed`) or refunded (`order.refunded`). Gift-card orders: one message when the order settles: `order.completed` when every code is delivered, `order.refunded` when it is refunded or partly delivered (status `partial`, the delivered codes in `$event->order->codes`). Always update your order from `$event->order->status` (the whole order's status), forward only.

**Setup check.** When you save the webhook URL in your panel, we first send an unsigned check: a POST with the header `X-Shop2Topup-Event: webhook.test`, the body `{"event":"webhook.test","timestamp":"…"}` and no signature header. Answer it with any 2xx within 10 seconds and do nothing else, or the panel refuses the URL. The webhook secret is created only after this check passes, and every new save makes a new secret. Every other message is signed (the panel's *Test* button sends a signed `webhook.test`): verify it on the **raw body**, never on a re-encoded array.

### Plain PHP

```php
use Shop2Topup\Shop2TopupException;
use Shop2Topup\Webhook;

// The unsigned setup check sent when you save the URL: answer 2xx, do nothing else.
if (($_SERVER['HTTP_X_SHOP2TOPUP_EVENT'] ?? '') === 'webhook.test' && empty($_SERVER['HTTP_X_SHOP2TOPUP_SIGNATURE'])) {
    http_response_code(200);
    exit;
}
try {
    $event = Webhook::verify(
        file_get_contents('php://input'),
        $_SERVER['HTTP_X_SHOP2TOPUP_SIGNATURE'] ?? null,
        secret: getenv('SHOP2TOPUP_WEBHOOK_SECRET'),
    );
} catch (Shop2TopupException $e) {
    http_response_code(400);
    exit;
}
if ($event->order !== null) {
    // 1. Save the new status first: a quick write, safe to run twice. A 500 makes us try again.
    if (!markOrder($event->order->id, $event->order->status)) {
        http_response_code(500);
        exit;
    }
}
http_response_code(200);                         // 2. then answer (within 10 s)
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();                    // PHP-FPM: send the answer now
}
// 3. slow work (emails, delivery) only here, after answering
```

### Laravel

```php
Route::post('/shop2topup/webhook', function (Illuminate\Http\Request $request) {
    // The unsigned setup check sent when you save the URL: answer 2xx, do nothing else.
    if ($request->header('X-Shop2Topup-Event') === 'webhook.test' && !$request->hasHeader('X-Shop2Topup-Signature')) {
        return response('', 200);
    }
    try {
        $event = Shop2Topup\Webhook::verify(
            $request->getContent(),                           // raw body; never $request->all()
            $request->header('X-Shop2Topup-Signature'),
            secret: config('services.shop2topup.webhook_secret'),
        );
    } catch (Shop2Topup\Shop2TopupException $e) {
        return response('', 400);
    }
    if ($event->order) {
        // Save first (a quick, idempotent DB write; an exception answers 500 and we try again); slow work goes to a queued job.
        Shop2TopupOrder::markStatus($event->order->id, $event->order->status);
        dispatch(new NotifyBuyer($event->order->id))->afterResponse();
    }
    return response('', 200);
});
```

Exclude the route from CSRF verification (`VerifyCsrfToken::$except`).

### WordPress REST route

```php
add_action('rest_api_init', function () {
    register_rest_route('shop2topup/v1', '/webhook', [
        'methods' => 'POST',
        'permission_callback' => '__return_true',              // the signature is the authentication
        'callback' => function (WP_REST_Request $request) {
            // The unsigned setup check sent when you save the URL: answer 2xx, do nothing else.
            if ($request->get_header('x_shop2topup_event') === 'webhook.test'
                && (string) $request->get_header('x_shop2topup_signature') === '') {
                return new WP_REST_Response(['ok' => true], 200);
            }
            try {
                $event = Shop2Topup\Webhook::verify(
                    $request->get_body(),                       // raw body; never get_json_params()
                    $request->get_header('x_shop2topup_signature'),
                    secret: SHOP2TOPUP_WEBHOOK_SECRET,          // define() it in wp-config.php
                );
            } catch (Shop2Topup\Shop2TopupException $e) {
                return new WP_REST_Response(['error' => $e->code], 400);
            }
            if ($event->order) {
                // Save first (quick, idempotent), then answer; slow work in an async action.
                // Answer 500 when the save or the queueing failed (as_enqueue_async_action() returns 0): we try again.
                if (!shop2topup_mark_order($event->order->id, $event->order->status)
                    || (int) as_enqueue_async_action('shop2topup_notify_buyer', [$event->order->id]) === 0) {
                    return new WP_REST_Response(['error' => 'not saved'], 500);
                }
            }
            return new WP_REST_Response(['ok' => true], 200);
        },
    ]);
});
```

In a WordPress REST callback, read the header with `$request->get_header('x_shop2topup_signature')` (WordPress lower-cases header names and turns `-` into `_`); `$_SERVER['HTTP_X_SHOP2TOPUP_SIGNATURE']` also works.

**Save before 2xx.** Save the new status first (one quick write, safe to run twice), then answer 2xx within 10 seconds, then do slow work (emails, delivery to your buyer). A 2xx ends the tries; an error answer makes us try again.

**Retries.** A delivery that does not get a 2xx within 10 seconds (network error, timeout, any other status, a redirect) is sent again 30 seconds later and then 1 minute after that: 3 tries in all. Each try carries the order's current status, a fresh timestamp and a new signature. A message still waiting 1 hour after it was queued is dropped. So the same message can arrive more than once (keep your handler safe to run twice), and when your server is down for more than a few minutes the message is lost: keep the scheduled `getMany()` for orders still pending.

`$client->webhooks->verify()` does the same as `Webhook::verify()` with the client's `webhookSecret` option.

The body must be the raw request **string** (`file_get_contents('php://input')`, `$request->getContent()`, `$request->get_body()`, or `(string) $request->getBody()` for a PSR-7 request); an array or any object is refused with `WEBHOOK_SIGNATURE_INVALID`.

To replay an old recorded message in a test, pass `tolerance: 0` (turns the age check off) or `now:` the message's own time (epoch seconds or a `DateTimeInterface`). Never in production.

## Options

```php
$s2t = new Shop2Topup\Client(getenv('SHOP2TOPUP_API_KEY'), [
    'baseUrl'       => 'https://shop2topup.com/api/endpoints/v1',  // or env SHOP2TOPUP_BASE_URL
    'timeout'       => 30,     // seconds per HTTP attempt
    'maxRetries'    => 2,      // extra attempts after the first
    'maxRetryWait'  => 30,     // longest server retry_after the SDK waits on its own
    'catalogCache'  => 300,    // how long games / categories / packs / find reuse a loaded list; 0 = always ask the API
    'catalogCacheDir' => null, // folder for those lists, shared by your pages; null = a private folder in the temp folder
    'webhookSecret' => getenv('SHOP2TOPUP_WEBHOOK_SECRET'),
    'userAgent'     => 'my-shop/1.0',
]);
```

Every duration is in seconds. The SDK retries by itself, up to `maxRetries` more times: transport errors and timeouts (back-off 0.5 s, then 1 s), 5xx answers (the server's `retry_after` when it gives one, else the back-off), and an error that asks for a wait of at most `maxRetryWait`: a short 429, `PLAYER_BUSY`, a `409 PRICING_UPDATING`. A longer wait is never slept through: the error comes straight to you (a `503 PLAYER_CHECK_UNAVAILABLE` asking for 60 s, the daily player-check quota). Anything else comes straight to you.

### Your own HTTP client

```php
// Any PSR-18 client with PSR-17 factories (Guzzle, Symfony HttpClient + nyholm/psr7...)
$s2t = new Shop2Topup\Client($key, [
    'transport'      => $psr18Client,
    'requestFactory' => $psr17Factory,
    'streamFactory'  => $psr17Factory,
]);

// Or any callable: fn (Shop2Topup\Http\HttpRequest $r): Shop2Topup\Http\HttpResponse
// (throw Shop2Topup\Http\TransportException when no answer arrived). Useful for tests and for wp_remote_request().
```

The built-in transport never follows redirects. **An injected PSR-18 client must be configured not to follow redirects**: redirects are that client's business, and some follow them by default (for example Symfony HttpClient: create it with `['max_redirects' => 0]`). The SDK still refuses any 3xx it sees (`UNEXPECTED_RESPONSE`, never retried). With PSR-18 the per-attempt timeout is your client's own setting.

## Development

```bash
composer install
vendor/bin/phpunit                         # unit tests (no network)
composer check-errors                      # src/ErrorCode.php matches spec/error-catalog.json
vendor/bin/phpstan analyse                 # level 8, checked against PHP 8.2
```

License: MIT ([LICENSE](https://github.com/shop2topup/sdk-php/blob/main/LICENSE)). The Shop2Topup API itself is governed by the Shop2Topup Terms of Service.
