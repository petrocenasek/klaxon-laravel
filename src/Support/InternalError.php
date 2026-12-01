<?php

namespace Klaxon\Laravel\Support;

use Throwable;

/**
 * Chyba uvnitř knihovny. Nikdy se nezachytává ani neloguje přes Laravel logger (žádná rekurze, kap. 7.1);
 * za proces se zapíše nejvýš jeden řádek do error_log().
 */
final class InternalError
{
    private static bool $written = false;

    /** Náhradní zapisovač pro testy; null = error_log(). */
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
            // Ani zápis chyby nesmí aplikaci ublížit.
        }
    }

    /** Pro testy: další chyba se zase smí zapsat. */
    public static function reset(): void
    {
        self::$written = false;
    }
}
