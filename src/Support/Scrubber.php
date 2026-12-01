<?php

namespace Klaxon\Laravel\Support;

/**
 * Filtr citlivých dat (zadání 7.5, protokol kap. 5): hodnoty pod citlivými klíči nahradí „[Filtered]“,
 * bez ohledu na velikost písmen a v libovolné hloubce.
 */
final class Scrubber
{
    public const FILTERED = '[Filtered]';

    /** Klíče, které se filtrují vždy (seznam z konfigurace se jen přidává). */
    public const DEFAULT_KEYS = [
        'password', 'password_confirmation', 'token', '_token', 'secret', 'api_key', 'authorization',
        'cookie', 'set-cookie', 'x-csrf-token', 'x-xsrf-token', 'session',
    ];

    /** @var array<string, true> */
    private array $keys = [];

    /** @param  iterable<mixed>  $extraKeys */
    public function __construct(iterable $extraKeys = [])
    {
        foreach ([...self::DEFAULT_KEYS, ...$extraKeys] as $key) {
            if (is_string($key) && $key !== '') {
                $this->keys[strtolower($key)] = true;
            }
        }
    }

    public function isSensitive(int|string $key): bool
    {
        return is_string($key) && isset($this->keys[strtolower($key)]);
    }

    /**
     * @param  array<mixed>  $data
     * @return array<mixed>
     */
    public function scrub(array $data, int $depth = 0): array
    {
        foreach ($data as $key => $value) {
            if ($this->isSensitive($key)) {
                $data[$key] = self::FILTERED;
            } elseif (is_array($value) && $depth < 20) {
                $data[$key] = $this->scrub($value, $depth + 1);
            }
        }

        return $data;
    }

    /** Odfiltruje hodnoty parametrů v query stringu URL; zbytek adresy nechá beze změny. */
    public function scrubUrl(string $url): string
    {
        $position = strpos($url, '?');
        if ($position === false) {
            return $url;
        }

        $fragment = '';
        $query = substr($url, $position + 1);
        if (($hash = strpos($query, '#')) !== false) {
            $fragment = substr($query, $hash);
            $query = substr($query, 0, $hash);
        }

        $parts = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$name] = explode('=', $pair, 2);
            // Klíč „user[password]“ se posuzuje i podle poslední části v hranatých závorkách.
            $decoded = urldecode($name);
            $leaf = preg_match('/\[([^\[\]]*)\]$/', $decoded, $match) === 1 ? $match[1] : $decoded;
            $base = strstr($decoded, '[', true) ?: $decoded;

            $parts[] = $this->isSensitive($decoded) || $this->isSensitive($leaf) || $this->isSensitive($base)
                ? $name.'='.self::FILTERED
                : $pair;
        }

        return substr($url, 0, $position).'?'.implode('&', $parts).$fragment;
    }

    /**
     * Argumenty příkazu z konzole: hodnoty voleb s citlivým názvem (--password=…, --token …) se odfiltrují.
     *
     * @param  list<string>  $arguments
     * @return list<string>
     */
    public function scrubArguments(array $arguments): array
    {
        $result = [];
        $hideNext = false;

        foreach ($arguments as $argument) {
            if ($hideNext) {
                $result[] = self::FILTERED;
                $hideNext = false;

                continue;
            }

            if (preg_match('/^(--?)([^=]+)(=(.*))?$/s', $argument, $match) === 1 && $this->isSensitive($match[2])) {
                if (isset($match[3]) && $match[3] !== '') {
                    $result[] = $match[1].$match[2].'='.self::FILTERED;
                } else {
                    $result[] = $argument;
                    $hideNext = true;
                }

                continue;
            }

            $result[] = $argument;
        }

        return $result;
    }
}
