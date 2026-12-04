<?php

declare(strict_types=1);

namespace Shop2Topup;

use Shop2Topup\Internal\Json;
use Shop2Topup\Internal\Time;
use Shop2Topup\Model\Order;
use Shop2Topup\Model\WebhookEvent;

/**
 * Webhook verification without a client (a receiver often holds the webhook secret, not the API key).
 *
 *     $event = Shop2Topup\Webhook::verify(
 *         file_get_contents('php://input'),
 *         $_SERVER['HTTP_X_SHOP2TOPUP_SIGNATURE'] ?? null,
 *         secret: getenv('SHOP2TOPUP_WEBHOOK_SECRET'),
 *     );
 */
final class Webhook
{
    /** Name of the signature header. */
    public const SIGNATURE_HEADER = 'X-Shop2Topup-Signature';
    /** Default largest gap, in seconds, between now and the body timestamp. */
    public const DEFAULT_TOLERANCE = 300;

    private const SIGNATURE = '/^sha256=([0-9a-fA-F]{64})$/D';

    private function __construct()
    {
    }

    /**
     * Verifies a Shop2Topup webhook delivery and returns the event (SDK_CONTRACT.md §7).
     *
     * Hash the raw body exactly as received (file_get_contents('php://input'), Laravel $request->getContent(),
     * WordPress $request->get_body()); never a json_decode / json_encode round trip.
     *
     * The setup check we send when you save the URL in the panel is unsigned (header X-Shop2Topup-Event: webhook.test,
     * no signature header): answer it with 2xx and do nothing else, before calling verify(). Every other delivery is
     * signed: verify it. A delivery that gets no 2xx within 10 s is sent again 30 s and then 1 min later (3 tries in
     * all), so save the status before answering 2xx and keep the handler safe to run twice.
     *
     * @param string                                      $rawBody         the raw request body string, exactly as received (a PSR-7 stream: (string) $request->getBody()); anything else → WEBHOOK_SIGNATURE_INVALID
     * @param string|list<string>|null                    $signatureHeader the X-Shop2Topup-Signature value (a one-element list, as PSR-7 getHeader() gives, is accepted)
     * @param string|false|null                           $secret          your webhook secret; getenv()'s false counts as missing
     * @param int|float                                   $tolerance       seconds; 0 turns the age check off
     * @param \DateTimeInterface|int|float|null           $now             the verifier's clock (epoch seconds or a date); default now
     *
     * @throws Shop2TopupException WEBHOOK_SECRET_MISSING, WEBHOOK_SIGNATURE_INVALID, WEBHOOK_PAYLOAD_INVALID or WEBHOOK_TIMESTAMP_TOO_OLD
     */
    public static function verify(
        mixed $rawBody,
        mixed $signatureHeader,
        #[\SensitiveParameter] string|false|null $secret = null,
        int|float $tolerance = self::DEFAULT_TOLERANCE,
        \DateTimeInterface|int|float|null $now = null
    ): WebhookEvent {
        if (!is_string($secret) || $secret === '') {
            throw Shop2TopupException::sdk(ErrorCode::WEBHOOK_SECRET_MISSING, 'No webhook secret: pass secret: (or set the webhookSecret option on the client).');
        }

        $header = null;
        if (is_string($signatureHeader)) {
            $header = $signatureHeader;
        } elseif (is_array($signatureHeader) && count($signatureHeader) === 1) {
            $first = reset($signatureHeader);
            $header = is_string($first) ? $first : null;
        }
        if ($header === null || trim($header) === '') {
            throw self::invalidSignature('the X-Shop2Topup-Signature header is missing');
        }
        if (preg_match(self::SIGNATURE, trim($header), $m) !== 1) {
            throw self::invalidSignature('the header is not sha256=<64 hex characters>');
        }

        // Only a string (§10.19): an object, even a Stringable one, may be a parsed payload whose string form is
        // not the bytes that were signed. A PSR-7 stream: pass (string) $request->getBody().
        if (!is_string($rawBody)) {
            throw self::invalidSignature('the body must be the raw request body string, not a parsed array or an object (for a PSR-7 stream pass (string) $request->getBody())');
        }
        $bytes = $rawBody;

        $expected = hash_hmac('sha256', $bytes, $secret, true);
        $given = (string) hex2bin(strtolower($m[1]));
        if (!hash_equals($expected, $given)) {
            throw self::invalidSignature('HMAC mismatch (wrong secret, or the body was changed or re-serialised)');
        }

        [$ok, $parsed] = Json::decode($bytes);
        if (!$ok) {
            throw self::invalidPayload('the body is not JSON');
        }
        if (!Json::isRecord($parsed) || $parsed === []) {
            throw self::invalidPayload('the body is not a JSON object');
        }
        $type = $parsed['event'] ?? null;
        $timestamp = $parsed['timestamp'] ?? null;
        if (!is_string($type) || $type === '' || Json::isMarked($type)) {
            throw self::invalidPayload('`event` is missing');
        }
        $sentAt = is_string($timestamp) && preg_match(Time::ISO_WITH_ZONE, $timestamp) === 1 ? Time::parse($timestamp) : null;
        if ($sentAt === null) {
            throw self::invalidPayload('`timestamp` is not an ISO date');
        }

        if ($tolerance > 0) {
            if ($now === null) {
                $nowSeconds = microtime(true);
            } elseif ($now instanceof \DateTimeInterface) {
                $nowSeconds = Time::epoch($now);
            } else {
                $nowSeconds = (float) $now;
            }
            $age = abs($nowSeconds - Time::epoch($sentAt));
            if ($age > $tolerance) {
                throw Shop2TopupException::sdk(
                    ErrorCode::WEBHOOK_TIMESTAMP_TOO_OLD,
                    sprintf('Webhook timestamp is %d s away from now (tolerance %s s): replayed, or the server clock is off.', (int) round($age), (string) $tolerance)
                );
            }
        }

        $data = $parsed['data'] ?? null;
        $order = str_starts_with($type, 'order.') && Json::isRecord($data) ? Order::fromApi($data) : null;
        $message = Json::isRecord($data) && is_string($data['message'] ?? null) && !Json::isMarked($data['message']) ? $data['message'] : null;

        return new WebhookEvent($type, $sentAt, $order, $message, Json::unmark($parsed));
    }

    private static function invalidSignature(string $why): Shop2TopupException
    {
        return Shop2TopupException::sdk(ErrorCode::WEBHOOK_SIGNATURE_INVALID, 'Webhook signature is not valid: ' . $why . '.');
    }

    private static function invalidPayload(string $why): Shop2TopupException
    {
        return Shop2TopupException::sdk(ErrorCode::WEBHOOK_PAYLOAD_INVALID, 'Webhook body is signed correctly but is not a Shop2Topup event: ' . $why . '.');
    }
}
