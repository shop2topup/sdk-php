<?php

declare(strict_types=1);

namespace Shop2Topup\Internal;

/**
 * JSON decoding that keeps every fractional number exactly as the server wrote it.
 *
 * PHP's json_decode turns 0.95 into a float, and a float cannot hold most decimals exactly.
 * Before decoding, every number token with a '.' or an exponent is rewritten into a marked
 * string ("\0#" + the token text). The mappers read money from that text with Money::from(),
 * and unmark() turns the markers into the exact number text ("0.950001", a plain string) for the
 * `raw` arrays and error details users see: a float never appears there (SDK_CONTRACT.md §10.19).
 *
 * @internal
 */
final class Json
{
    /** Prefix of a marked number. A server string never starts with a NUL byte. */
    public const MARK = "\x00#";

    /** One JSON string (skipped as is) or one JSON number. */
    private const TOKENS = '/"(?:[^"\\\\]++|\\\\.)*+"|-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?/s';

    private function __construct()
    {
    }

    /**
     * Decodes JSON text. Fractional numbers come back as marked strings (see the class comment).
     *
     * @return array{0: bool, 1: mixed} [parsed ok, value]
     */
    public static function decode(string $text): array
    {
        if (trim($text) === '') {
            return [false, null];
        }
        $marked = preg_replace_callback(
            self::TOKENS,
            static function (array $m): string {
                $t = $m[0];
                if ($t[0] === '"' || strpbrk($t, '.eE') === false) {
                    return $t;
                }
                return '"\\u0000#' . $t . '"';
            },
            $text
        );
        if (!is_string($marked)) {
            $marked = $text;
        }
        try {
            $value = json_decode($marked, true, 512, JSON_BIGINT_AS_STRING | JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            return [false, null];
        }
        return [true, $value];
    }

    /** true for a marked number string. */
    public static function isMarked(mixed $v): bool
    {
        return is_string($v) && strncmp($v, self::MARK, 2) === 0;
    }

    /** The number text of a marked string. */
    public static function markedText(string $v): string
    {
        return substr($v, 2);
    }

    /**
     * Turns marked numbers into their exact number text, a plain string (for `raw` arrays and error details).
     * Never a float: "0.950001" stays "0.950001", "123456789012.123456" keeps every digit.
     */
    public static function unmark(mixed $v): mixed
    {
        if (is_array($v)) {
            foreach ($v as $k => $item) {
                if (is_array($item) || self::isMarked($item)) {
                    $v[$k] = self::unmark($item);
                }
            }
            return $v;
        }
        if (self::isMarked($v)) {
            return substr($v, 2);
        }
        return $v;
    }

    /**
     * A JSON object (a non-list array; an empty array counts, since {} and [] decode alike).
     *
     * @phpstan-assert-if-true array<string, mixed> $v
     */
    public static function isRecord(mixed $v): bool
    {
        return is_array($v) && ($v === [] || !array_is_list($v));
    }

    /**
     * A JSON array (a list).
     *
     * @phpstan-assert-if-true list<mixed> $v
     */
    public static function isList(mixed $v): bool
    {
        return is_array($v) && array_is_list($v);
    }

    /** Encodes for error details / messages; never throws. Marked numbers are written back as the exact number tokens. */
    public static function encode(mixed $v): string
    {
        $s = json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if (!is_string($s)) {
            return '';
        }
        $out = preg_replace('/"\\\\u0000#(-?\d+(?:\.\d+)?(?:[eE][+-]?\d+)?)"/', '$1', $s);
        return is_string($out) ? $out : $s;
    }
}
