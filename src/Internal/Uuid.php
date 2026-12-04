<?php

declare(strict_types=1);

namespace Shop2Topup\Internal;

/**
 * @internal
 */
final class Uuid
{
    /** Any UUID version: xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx (hex). */
    private const PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di';

    private function __construct()
    {
    }

    /** A random UUID v4 from random_bytes() (a CSPRNG). */
    public static function v4(): string
    {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        $h = bin2hex($b);
        return substr($h, 0, 8) . '-' . substr($h, 8, 4) . '-' . substr($h, 12, 4) . '-' . substr($h, 16, 4) . '-' . substr($h, 20, 12);
    }

    public static function isValid(mixed $v): bool
    {
        return is_string($v) && preg_match(self::PATTERN, $v) === 1;
    }
}
