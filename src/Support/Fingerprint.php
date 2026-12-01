<?php

namespace Klaxon\Laravel\Support;

/**
 * Otisk události podle protokolu, kap. 4 – stejný algoritmus jako na serveru. Knihovna ho používá
 * pro slučování opakování v lokální frontě (zadání 7.3).
 */
final class Fingerprint
{
    /** @param  array<string, mixed>  $event */
    public static function compute(array $event): string
    {
        return hash('sha256', self::material($event));
    }

    /** @param  array<string, mixed>  $event */
    public static function material(array $event): string
    {
        $explicit = $event['fingerprint'] ?? null;
        if (is_string($explicit) && $explicit !== '') {
            return "custom\n".$explicit;
        }

        $level = (string) ($event['level'] ?? '');
        $message = (string) ($event['message'] ?? '');
        $type = '';

        $chain = $event['exception'] ?? null;
        if (is_array($chain) && $chain !== []) {
            $inner = $chain[array_key_last($chain)];
            $type = (string) ($inner['type'] ?? '');

            $frames = [];
            foreach (($inner['frames'] ?? []) as $frame) {
                if (($frame['in_app'] ?? false) !== true) {
                    continue;
                }

                $frames[] = self::frame($frame);
                if (count($frames) === 5) {
                    break;
                }
            }

            if ($frames !== []) {
                $code = $inner['code'] ?? null;

                return "exception\n".$type."\n".($code === null ? '' : (string) $code)."\n".implode("\n", $frames);
            }

            if (isset($inner['message']) && is_string($inner['message'])) {
                $message = $inner['message'];
            }
        }

        return "message\n".$level."\n".$type."\n".self::normalize($message);
    }

    /** Normalizace zprávy podle protokolu, kap. 4.1. */
    public static function normalize(string $message): string
    {
        $text = mb_substr(Text::utf8($message), 0, 1000, 'UTF-8');

        // Bez modifikátoru „u“: v PHP zapíná i unicodové třídy znaků (UCP), protokol ale chce ASCII \b, \d, \s.
        // V bajtovém režimu se vícebajtové znaky UTF-8 nikdy nerozdělí – všechny hranice shod jsou ASCII znaky.
        $replacements = [
            '/\'(?:[^\'\\\\]|\\\\.)*\'/s' => '?',
            '/"(?:[^"\\\\]|\\\\.)*"/s' => '?',
            '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i' => '<uuid>',
            '/[^\s@\'"<>()]+@[^\s@\'"<>()]+\.[a-z]{2,}/i' => '<email>',
            '/\b0x[0-9a-f]+\b/i' => '<hex>',
            '/\b(?=[0-9a-f]*\d)(?=[0-9a-f]*[a-f])[0-9a-f]{8,}\b/i' => '<hex>',
            '/\b\d+(?:\.\d+)?\b/' => '?',
            '/\?(?:\s*,\s*\?)+/' => '?',
            '/\s+/' => ' ',
        ];

        foreach ($replacements as $pattern => $replacement) {
            $text = preg_replace($pattern, $replacement, $text) ?? $text;
        }

        return trim($text, " \t\n\r\v\f");
    }

    /** @param  array<string, mixed>  $frame */
    private static function frame(array $frame): string
    {
        $file = str_replace('\\', '/', (string) ($frame['file'] ?? ''));
        $function = preg_replace('/\{closure:[^}]*\}/', '{closure}', (string) ($frame['function'] ?? '')) ?? '';
        $class = $frame['class'] ?? null;

        return $file.':'.(is_string($class) && $class !== '' ? $class.'::' : '').$function;
    }
}
