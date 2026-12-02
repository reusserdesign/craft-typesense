<?php

namespace reusser\typesense\support;

/**
 * Where a go-live/expiry sweep starts looking: just before the last run, or an hour back the first time.
 */
final class SweepWindow
{
    public const FIRST_RUN = 3600;

    public const OVERLAP = 300;

    public const MAX = 7 * 86400;

    public static function start(?int $lastRun, int $now): int
    {
        $start = $lastRun !== null && $lastRun <= $now ? $lastRun - self::OVERLAP : $now - self::FIRST_RUN;

        return max($start, $now - self::MAX);
    }
}
