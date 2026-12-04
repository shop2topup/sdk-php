<?php

declare(strict_types=1);

namespace Shop2Topup\Internal;

/**
 * Typed reads from a decoded (marked) server object.
 *
 * @internal
 */
final class Read
{
    private function __construct()
    {
    }

    public static function str(mixed $v): ?string
    {
        return is_string($v) && !Json::isMarked($v) ? $v : null;
    }

    public static function nonEmpty(mixed $v): ?string
    {
        $s = self::str($v);
        return $s !== null && $s !== '' ? $s : null;
    }

    /** An integer, from an int, a whole JSON number or a digit string; else $fallback. */
    public static function int(mixed $v, int $fallback = 0): int
    {
        if (is_int($v)) {
            return $v;
        }
        if (Json::isMarked($v)) {
            $v = (float) Json::markedText($v);
        }
        if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) < PHP_INT_MAX) {
            return (int) $v;
        }
        if (is_string($v) && preg_match('/^-?\d+$/D', trim($v)) === 1) {
            return (int) trim($v);
        }
        return $fallback;
    }

    /**
     * Strings of a JSON array (others converted with their JSON text); [] when not an array.
     *
     * @return list<string>
     */
    public static function strings(mixed $v): array
    {
        if (!Json::isList($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $item) {
            if (is_string($item) && !Json::isMarked($item)) {
                $out[] = $item;
            } elseif (Json::isMarked($item)) {
                $out[] = Json::markedText($item);
            } elseif (is_int($item)) {
                $out[] = (string) $item;
            } elseif (is_bool($item)) {
                $out[] = $item ? 'true' : 'false';
            } elseif ($item !== null) {
                $out[] = Json::encode($item);
            }
        }
        return $out;
    }

    /**
     * The JSON objects of a JSON array.
     *
     * @return list<array<string, mixed>>
     */
    public static function records(mixed $v): array
    {
        if (!Json::isList($v)) {
            return [];
        }
        $out = [];
        foreach ($v as $item) {
            if (Json::isRecord($item)) {
                $out[] = $item;
            }
        }
        return $out;
    }
}
