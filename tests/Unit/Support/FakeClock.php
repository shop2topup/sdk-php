<?php

declare(strict_types=1);

namespace Shop2Topup\Tests\Unit\Support;

/** A fake clock: sleep() advances now at once and records each duration (seconds). */
final class FakeClock
{
    public float $now;
    /** @var list<float> */
    public array $sleeps = [];

    public function __construct(?float $start = null)
    {
        $this->now = $start ?? (float) strtotime('2026-12-02T10:00:00Z');
    }

    public function clock(): float
    {
        return $this->now;
    }

    public function sleep(float $seconds): void
    {
        $this->sleeps[] = $seconds;
        $this->now += $seconds;
    }
}
