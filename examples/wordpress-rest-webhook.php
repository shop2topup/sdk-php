<?php

/**
 * Plugin Name: Shop2Topup webhook receiver (example)
 * Description: Receives Shop2Topup webhooks at /wp-json/shop2topup/v1/webhook and verifies them on the raw body.
 *
 * When you save the URL, the panel first sends an unsigned setup check (header X-Shop2Topup-Event: webhook.test, no
 * signature header): this route answers it 200 and does nothing else. The webhook secret is shown only after that
 * check passed (every save makes a new one). Put it in wp-config.php:  define('SHOP2TOPUP_WEBHOOK_SECRET', '...');
 * Load the SDK with Composer (vendor/autoload.php inside your plugin). Never call orders->wait() from a page or
 * REST request: poll pending orders from WP-Cron or Action Scheduler instead.
 */

declare(strict_types=1);

use Shop2Topup\Shop2TopupException;
use Shop2Topup\Webhook;

if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/vendor/autoload.php';

add_action('rest_api_init', static function (): void {
    register_rest_route('shop2topup/v1', '/webhook', [
        'methods' => 'POST',
        'permission_callback' => '__return_true',   // the HMAC signature is the authentication
        'callback' => static function (WP_REST_Request $request) {
            // The unsigned setup check sent when you save the URL in the panel: answer 2xx, do nothing else.
            if ($request->get_header('x_shop2topup_event') === 'webhook.test'
                && (string) $request->get_header('x_shop2topup_signature') === '') {
                return new WP_REST_Response(['ok' => true], 200);
            }
            // Everything else is signed: verify it.
            try {
                $event = Webhook::verify(
                    $request->get_body(),                                   // the raw body, never get_json_params()
                    $request->get_header('x_shop2topup_signature'),
                    secret: defined('SHOP2TOPUP_WEBHOOK_SECRET') ? (string) constant('SHOP2TOPUP_WEBHOOK_SECRET') : null,
                );
            } catch (Shop2TopupException $e) {
                return new WP_REST_Response(['error' => $e->code], 400);
            }

            if ($event->order !== null) {
                // Save first, then answer. as_enqueue_async_action() is a quick database write (the update is stored
                // before the 200 goes out); the slow work runs later in that background job, which must be idempotent:
                // the same message can arrive more than once, top-ups send one per unit, gift cards one when the
                // order settles. It returns 0 when nothing was queued: answer 500 then, so we try again (3 tries).
                $queued = as_enqueue_async_action('shop2topup_order_update', [
                    'order_id' => $event->order->id,
                    'status' => $event->order->status,
                ]);
                if ((int) $queued === 0) {
                    return new WP_REST_Response(['error' => 'not queued'], 500);
                }
            }
            return new WP_REST_Response(['ok' => true], 200);
        },
    ]);
});
