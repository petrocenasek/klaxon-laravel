<?php

namespace Klaxon\Laravel\Report;

/**
 * The "report" section of config/klaxon.php with defaults. mergeConfigFrom merges only the first level, so an
 * application with an older published config (or a config cached before the upgrade) has no section at all, and one
 * that published only some keys lacks the rest: every missing key falls back to its default here.
 */
final class ReportConfig
{
    public const MIN_INTERVAL = 5;

    public const MAX_INTERVAL = 10080;

    public const DEFAULT_INTERVAL = 60;

    public function __construct(
        public readonly bool $enabled = true,
        /** KLAXON_REPORT_INTERVAL in minutes, clamped to 5-10080; null = not set by the application. */
        public readonly ?int $interval = null,
        public readonly bool $packages = true,
        public readonly ?string $npmLock = null,
        public readonly bool $checks = true,
    ) {}

    /** @param  array<string, mixed>  $klaxon  the whole klaxon config */
    public static function from(array $klaxon): self
    {
        $report = is_array($klaxon['report'] ?? null) ? $klaxon['report'] : [];
        $npmLock = $report['npm_lock'] ?? null;

        return new self(
            enabled: self::bool($report['enabled'] ?? true, true),
            interval: self::applicationInterval($report['interval'] ?? null),
            packages: self::bool($report['packages'] ?? true, true),
            npmLock: is_string($npmLock) && trim($npmLock) !== '' ? trim($npmLock) : null,
            checks: self::bool($report['checks'] ?? true, true),
        );
    }

    /** The server's interval (a JSON integer) is used only within the bounds; any other value is ignored. */
    public static function serverInterval(mixed $value): ?int
    {
        return is_int($value) && $value >= self::MIN_INTERVAL && $value <= self::MAX_INTERVAL ? $value : null;
    }

    /** The application's own interval is clamped to the bounds (an explicit wish, just too short or too long). */
    private static function applicationInterval(mixed $value): ?int
    {
        $minutes = self::integer($value);

        return $minutes === null ? null : max(self::MIN_INTERVAL, min(self::MAX_INTERVAL, $minutes));
    }

    private static function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value)) {
            $value = trim($value);
        }

        if ((! is_string($value) && ! is_float($value)) || ! is_numeric($value)) {
            return null;
        }

        $number = (float) $value;
        if (is_nan($number)) {
            return null;
        }

        // Absurdly large values only need to land outside the bounds - without an out-of-range float cast.
        if (abs($number) >= 1e12) {
            return $number > 0 ? PHP_INT_MAX : PHP_INT_MIN;
        }

        return (int) round($number);
    }

    private static function bool(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
    }
}
