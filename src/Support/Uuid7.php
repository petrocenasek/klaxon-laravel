<?php

namespace Klaxon\Laravel\Support;

/**
 * UUID version 7 (RFC 9562): 48 bits of time in milliseconds + randomness. Own implementation so that it does
 * not depend on the Laravel / ramsey/uuid version.
 */
final class Uuid7
{
    public static function generate(?float $timestamp = null): string
    {
        $millis = (int) floor(($timestamp ?? microtime(true)) * 1000);
        $time = str_pad(dechex($millis), 12, '0', STR_PAD_LEFT);
        $random = bin2hex(random_bytes(10));

        $version = '7'.substr($random, 0, 3);
        $variant = dechex(0x8 | (hexdec($random[3]) & 0x3)).substr($random, 4, 3);
        $node = substr($random, 7, 12);

        return substr($time, 0, 8).'-'.substr($time, 8, 4).'-'.$version.'-'.$variant.'-'.$node;
    }
}
