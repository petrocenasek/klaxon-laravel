<?php

namespace Klaxon\Laravel\Report;

use Throwable;

/**
 * Best-effort helpers for collectors (spec ZADANI-STAV 3.4, 3.5): a value that cannot be determined is null, never
 * an exception. Files are read with "@" because Laravel turns warnings (a missing /proc file, open_basedir) into an
 * ErrorException; under "@" its handler lets them pass. Nothing is logged - an hourly line would only be noise.
 */
final class Safely
{
    /**
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T|null
     */
    public static function call(callable $callback, mixed $fallback = null): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            return $fallback;
        }
    }

    /** Contents of a regular file, at most $maxBytes; null when it is missing, unreadable, blocked or larger. */
    public static function read(string $path, int $maxBytes = 1024 * 1024): ?string
    {
        try {
            if (! @is_file($path) || ! @is_readable($path)) {
                return null;
            }

            // /proc files report size 0, so the size is checked only for ordinary files.
            $size = @filesize($path);
            if (is_int($size) && $size > $maxBytes) {
                return null;
            }

            $content = @file_get_contents($path, false, null, 0, $maxBytes + 1);
            if (! is_string($content) || strlen($content) > $maxBytes) {
                return null;
            }

            return $content;
        } catch (Throwable) {
            return null;
        }
    }

    /** First line of a small file, trimmed (cgroup values such as memory.max). */
    public static function readLine(string $path): ?string
    {
        $content = self::read($path, 64 * 1024);
        if ($content === null) {
            return null;
        }

        $line = trim(strtok($content, "\n") ?: '');

        return $line === '' ? null : $line;
    }
}
