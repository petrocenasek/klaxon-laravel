<?php

namespace Klaxon\Laravel\Support;

/**
 * How often the scheduler runs klaxon:flush and how often a heartbeat goes out (KLAXON_FLUSH_INTERVAL,
 * KLAXON_HEARTBEAT_INTERVAL, in minutes). Values from .env are strings: anything that is not a number falls back
 * to the default, a number out of range is clamped. Reading the config never throws (spec 7.1).
 */
final class Intervals
{
    public const FLUSH_DEFAULT = 1;

    public const FLUSH_MAX = 60;

    public const HEARTBEAT_DEFAULT = 5;

    public const HEARTBEAT_MAX = 1440;

    /**
     * A run of the scheduler or a job may come a few seconds early against the last heartbeat (the previous send
     * took a while): within this margin the heartbeat is due, so it does not slip by a whole flush interval.
     */
    public const HEARTBEAT_GRACE_SECONDS = 30;

    /** Minutes between klaxon:flush runs from the scheduler (1-60). */
    public static function flushMinutes(): int
    {
        return self::minutes(self::config('flush_interval'), self::FLUSH_DEFAULT, self::FLUSH_MAX);
    }

    /** Minutes between heartbeats (1-1440). */
    public static function heartbeatMinutes(): int
    {
        return self::minutes(self::config('heartbeat_interval'), self::HEARTBEAT_DEFAULT, self::HEARTBEAT_MAX);
    }

    /** Cron expression for klaxon:flush; a step that does not divide 60 restarts at the full hour. */
    public static function flushCron(): string
    {
        $minutes = self::flushMinutes();

        return match (true) {
            $minutes === 1 => '* * * * *',
            $minutes === 60 => '0 * * * *',
            default => '*/'.$minutes.' * * * *',
        };
    }

    /** Short description for klaxon:status, e.g. "every minute", "every 5 minutes". */
    public static function describe(int $minutes): string
    {
        return $minutes === 1 ? 'every minute' : 'every '.$minutes.' minutes';
    }

    private static function config(string $key): mixed
    {
        $config = config('klaxon');

        return is_array($config) ? ($config[$key] ?? null) : null;
    }

    private static function minutes(mixed $value, int $default, int $max): int
    {
        if (is_string($value)) {
            $value = trim($value);
        }
        if ($value === null || $value === '' || (! is_int($value) && ! is_float($value) && ! (is_string($value) && is_numeric($value)))) {
            return $default;
        }

        $number = (float) $value;
        if (is_nan($number)) {
            return $default;
        }

        return (int) max(1, min($max, round($number)));
    }
}
