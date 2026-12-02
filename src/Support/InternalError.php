<?php

namespace Klaxon\Laravel\Support;

use Throwable;

/**
 * An error inside the library. Never captured or logged through the Laravel logger (no recursion, ch. 7.1);
 * at most one line per process is written to error_log().
 */
final class InternalError
{
    private static bool $written = false;

    /** Substitute writer for tests; null = error_log(). */
    public static ?\Closure $writer = null;

    public static function report(Throwable|string $error): void
    {
        if (self::$written) {
            return;
        }

        self::$written = true;

        try {
            $text = $error instanceof Throwable
                ? get_class($error).': '.$error->getMessage().' ('.$error->getFile().':'.$error->getLine().')'
                : $error;
            $line = '[klaxon] '.Text::limit(str_replace(["\r", "\n"], ' ', $text), 500);

            if (self::$writer !== null) {
                (self::$writer)($line);
            } else {
                error_log($line);
            }
        } catch (Throwable) {
            // Not even writing the error may harm the application.
        }
    }

    /** For tests: the next error may be written again. */
    public static function reset(): void
    {
        self::$written = false;
    }
}
