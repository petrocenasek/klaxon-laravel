<?php

namespace Klaxon\Laravel\Support;

/**
 * Small text helpers: valid UTF-8, truncation to bytes, times per the protocol.
 */
final class Text
{
    /** Replaces invalid UTF-8 sequences with U+FFFD (protocol ch. 4.1). */
    public static function utf8(string $value): string
    {
        if ($value === '' || preg_match('//u', $value) === 1) {
            return $value;
        }

        // ENT_SUBSTITUTE replaces invalid sequences with U+FFFD; decoding back restores the original characters.
        return htmlspecialchars_decode(htmlspecialchars($value, ENT_SUBSTITUTE | ENT_NOQUOTES, 'UTF-8'), ENT_NOQUOTES);
    }

    /** Truncates to at most $bytes bytes without splitting a UTF-8 character; marks the cut with "…". */
    public static function limit(string $value, int $bytes): string
    {
        $value = self::utf8($value);

        if (strlen($value) <= $bytes) {
            return $value;
        }

        return mb_strcut($value, 0, max(0, $bytes - 3), 'UTF-8').'…';
    }

    /** Time in the protocol format: ISO 8601 in UTC with milliseconds and "Z". */
    public static function isoTime(?float $timestamp = null): string
    {
        $timestamp ??= microtime(true);
        $seconds = (int) floor($timestamp);
        $millis = (int) floor(($timestamp - $seconds) * 1000);

        return gmdate('Y-m-d\TH:i:s', $seconds).sprintf('.%03dZ', min(999, $millis));
    }

    /** Unix time from ISO 8601 (null when it cannot be parsed). */
    public static function parseTime(mixed $value): ?float
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            $date = new \DateTimeImmutable($value);
        } catch (\Throwable) {
            return null;
        }

        return (float) $date->format('U.u');
    }
}
