<?php

declare(strict_types=1);

namespace Shop2Topup\Internal;

use Shop2Topup\ErrorCode;
use Shop2Topup\Shop2TopupException;

/**
 * @internal
 */
final class Fields
{
    private function __construct()
    {
    }

    /**
     * The `fields` map → field_name => string. null values are skipped; ints, floats and bools become strings;
     * anything else → INVALID_PARAMETER_FORMAT with details.field (§10.8).
     *
     * @param array<array-key, mixed> $fields
     * @return array<string, string>
     */
    public static function toStrings(array $fields): array
    {
        if ($fields !== [] && array_is_list($fields)) {
            throw Shop2TopupException::sdk(ErrorCode::INVALID_PARAMETER_FORMAT, 'fields must be an array of field_name => value, not a list.');
        }
        $out = [];
        foreach ($fields as $k => $v) {
            $name = (string) $k;
            if ($v === null) {
                continue;
            }
            if (is_string($v)) {
                $out[$name] = $v;
            } elseif (is_int($v)) {
                $out[$name] = (string) $v;
            } elseif (is_float($v) && is_finite($v)) {
                $text = json_encode($v);
                $out[$name] = is_string($text) ? $text : (string) $v;
            } elseif (is_bool($v)) {
                $out[$name] = $v ? 'true' : 'false';
            } else {
                throw Shop2TopupException::sdk(
                    ErrorCode::INVALID_PARAMETER_FORMAT,
                    'fields.' . $name . ' must be a string or a number.',
                    ['details' => ['field' => $name]]
                );
            }
        }
        return $out;
    }

    /**
     * JSON text of a request body: an empty map encodes as {} (never []), slashes and Unicode kept as is.
     *
     * @param array<string, mixed> $payload
     */
    public static function encode(array $payload): string
    {
        foreach ($payload as $k => $v) {
            if (is_array($v) && $v === []) {
                $payload[$k] = new \stdClass();
            }
        }
        return json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
