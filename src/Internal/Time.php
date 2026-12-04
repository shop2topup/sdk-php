<?php

declare(strict_types=1);

namespace Shop2Topup\Internal;

/**
 * @internal
 */
final class Time
{
    /** An ISO 8601 date-time with a zone (what the webhook body must carry). */
    public const ISO_WITH_ZONE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/D';

    /** A server date: ISO 8601, 'T' or space, zone optional (UTC when absent). */
    private const SERVER_DATE = '/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?)?(Z|[+-]\d{2}(:?\d{2})?)?$/Di';

    private function __construct()
    {
    }

    /** A server date string → DateTimeImmutable in UTC; anything else (null, '', garbage) → null. */
    public static function parse(mixed $v): ?\DateTimeImmutable
    {
        if (!is_string($v) || preg_match(self::SERVER_DATE, trim($v)) !== 1) {
            return null;
        }
        try {
            $utc = new \DateTimeZone('UTC');
            return (new \DateTimeImmutable(trim($v), $utc))->setTimezone($utc);
        } catch (\Exception $e) {
            return null;
        }
    }

    /** Epoch seconds (with microseconds) of a date. */
    public static function epoch(\DateTimeInterface $d): float
    {
        return (float) $d->format('U.u');
    }

    /** ISO 8601 UTC with milliseconds, like JavaScript's toISOString(). */
    public static function iso(\DateTimeInterface $d): string
    {
        return \DateTimeImmutable::createFromInterface($d)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z');
    }
}
