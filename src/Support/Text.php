<?php

namespace Klaxon\Laravel\Support;

/**
 * Drobné textové pomůcky: platné UTF-8, ořezání na bajty, časy podle protokolu.
 */
final class Text
{
    /** Nahradí neplatné sekvence UTF-8 znakem U+FFFD (protokol, kap. 4.1). */
    public static function utf8(string $value): string
    {
        if ($value === '' || preg_match('//u', $value) === 1) {
            return $value;
        }

        // ENT_SUBSTITUTE nahradí neplatné sekvence znakem U+FFFD; zpětný převod vrátí původní znaky.
        return htmlspecialchars_decode(htmlspecialchars($value, ENT_SUBSTITUTE | ENT_NOQUOTES, 'UTF-8'), ENT_NOQUOTES);
    }

    /** Ořízne na nejvýš $bytes bajtů tak, aby nerozsekl znak UTF-8; ořezání označí „…“. */
    public static function limit(string $value, int $bytes): string
    {
        $value = self::utf8($value);

        if (strlen($value) <= $bytes) {
            return $value;
        }

        return mb_strcut($value, 0, max(0, $bytes - 3), 'UTF-8').'…';
    }

    /** Čas ve formátu protokolu: ISO 8601 v UTC s milisekundami a „Z“. */
    public static function isoTime(?float $timestamp = null): string
    {
        $timestamp ??= microtime(true);
        $seconds = (int) floor($timestamp);
        $millis = (int) floor(($timestamp - $seconds) * 1000);

        return gmdate('Y-m-d\TH:i:s', $seconds).sprintf('.%03dZ', min(999, $millis));
    }

    /** Unixový čas z ISO 8601 (null, když nejde přečíst). */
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
