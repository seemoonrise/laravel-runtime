<?php

// The PHP `memory_limit` a queue-work worker runs with. queue:work stops itself between jobs once its memory use
// reaches --memory (MB), but only if PHP's own limit is higher; otherwise PHP dies first, in the middle of a job.
// So the worker is started with `-d memory_limit=<threshold + max(32, threshold / 8)>M` when the current limit is lower.
// A limit that is already unlimited or high enough is never touched, and one that cannot be read is replaced.

namespace Moonrise\Runtime\Process;

final class MemoryLimit
{
    private const int MINIMUM_HEADROOM_MEGABYTES = 32;

    private const int HEADROOM_DIVISOR = 8;

    private const int MEGABYTE = 1048576;

    /** The limit (MB) a worker with this restart threshold (MB) needs. */
    public static function wantedMegabytes(int $thresholdMegabytes): int
    {
        return $thresholdMegabytes + max(self::MINIMUM_HEADROOM_MEGABYTES, intdiv($thresholdMegabytes, self::HEADROOM_DIVISOR));
    }

    /**
     * The php arguments to put before artisan: the `-d` pair, or nothing when the current ini value is enough.
     *
     * @return list<string>
     */
    public static function flags(int $thresholdMegabytes, string $currentIniValue): array
    {
        $wanted = self::wantedMegabytes($thresholdMegabytes);
        $current = self::bytes($currentIniValue);

        if ($current !== null && ($current < 0 || $current >= $wanted * self::MEGABYTE)) {
            return [];
        }

        return ['-d', "memory_limit={$wanted}M"];
    }

    /** PHP's ini size syntax: bytes, or a K/M/G suffix in either case; a negative value is unlimited. Null when unreadable. */
    private static function bytes(string $value): ?int
    {
        if (preg_match('/^(-?\d+)([kmg]?)$/i', trim($value), $match) !== 1) {
            return null;
        }

        $multiplier = match (strtolower($match[2])) {
            'k' => 1024,
            'm' => self::MEGABYTE,
            'g' => 1024 * self::MEGABYTE,
            default => 1,
        };

        return (int) $match[1] < 0 ? -1 : (int) $match[1] * $multiplier;
    }
}
