<?php

/**
 * A webhook receiver in plain PHP (any host: Apache, nginx + PHP-FPM, shared hosting).
 * Point the reseller panel's webhook URL at this file over HTTPS.
 *
 * When you save the URL, the panel first sends an unsigned setup check (header X-Shop2Topup-Event: webhook.test,
 * no signature header): this file answers it 200 and does nothing else. The webhook secret is shown only after
 * that check passed (every save makes a new one): then put it in SHOP2TOPUP_WEBHOOK_SECRET.
 */

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Shop2Topup\Shop2TopupException;
use Shop2Topup\Webhook;

$signature = $_SERVER['HTTP_X_SHOP2TOPUP_SIGNATURE'] ?? null;

// The unsigned setup check sent when you save the URL in the panel: answer 2xx within 10 s and do nothing else.
if (($_SERVER['HTTP_X_SHOP2TOPUP_EVENT'] ?? '') === 'webhook.test' && ($signature === null || $signature === '')) {
    http_response_code(200);
    exit;
}

// Everything else is signed: verify it on the raw body, byte for byte. Never json_decode() then json_encode() it first.
$rawBody = (string) file_get_contents('php://input');

try {
    $event = Webhook::verify($rawBody, $signature, secret: getenv('SHOP2TOPUP_WEBHOOK_SECRET'));
} catch (Shop2TopupException $e) {
    http_response_code(400);
    echo $e->code;
    exit;
}

// 1. Save the new status FIRST (one quick write, safe to run twice). If the save fails, answer 500 (never 200): a 2xx
//    ends our tries, an error answer makes us try again (30 s and then 1 min later, 3 tries in all).
if ($event->order !== null) {
    // Top-ups: one message per unit delivered or refunded. Gift cards: one message when the order settles
    // (order.refunded also for a partly delivered order, status partial, delivered codes in $event->order->codes).
    // The same message can arrive more than once. Update your order only when its status moves forward
    // (pending → completed / partial / refunded), keyed on $event->order->id.
    $orderId = $event->order->id;
    $status = $event->order->status;
    error_log("shop2topup webhook {$event->type}: order {$orderId} is {$status}");
}

// 2. Then answer (within 10 s).
http_response_code(200);
echo 'ok';
if (function_exists('fastcgi_finish_request')) {
    fastcgi_finish_request();   // PHP-FPM: the answer leaves now
}

// 3. Slow work (emails, delivery) only here, after answering, or in a queue.
