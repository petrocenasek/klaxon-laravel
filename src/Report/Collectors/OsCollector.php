<?php

namespace Klaxon\Laravel\Report\Collectors;

use Klaxon\Laravel\Report\Backends;
use Klaxon\Laravel\Report\Collector;
use Klaxon\Laravel\Report\Safely;
use Klaxon\Laravel\Support\Text;

/**
 * runtime.os (protocol 7.1): system from /etc/os-release (id and version for the support check), kernel, architecture.
 * What the platform does not tell (Windows, open_basedir) is null.
 */
final class OsCollector implements Collector
{
    public function __construct(
        /** Filesystem root the system files are read from - "" = the real one, a directory in tests. */
        private readonly string $root = '',
    ) {}

    /** @return array<string, string|null> */
    public function collect(Backends $backends): array
    {
        $release = Safely::call(fn () => $this->osRelease(), []);

        return [
            'family' => PHP_OS_FAMILY,
            'id' => $release['ID'] ?? null,
            'version' => $release['VERSION_ID'] ?? null,
            'name' => $release['PRETTY_NAME'] ?? $release['NAME'] ?? null,
            'kernel' => $this->uname('r'),
            'arch' => $this->uname('m'),
        ];
    }

    /** @return array<string, string> */
    private function osRelease(): array
    {
        foreach (['/etc/os-release', '/usr/lib/os-release'] as $file) {
            $content = Safely::read($this->root.$file, 64 * 1024);
            if ($content !== null) {
                return $this->parse($content);
            }
        }

        return [];
    }

    /** @return array<string, string> KEY=value, optionally quoted (freedesktop os-release format) */
    private function parse(string $content): array
    {
        $values = [];
        foreach (preg_split('/\R/', $content) ?: [] as $line) {
            if (preg_match('/^\s*([A-Z0-9_]+)\s*=\s*(.*?)\s*$/', $line, $match) !== 1) {
                continue;
            }

            $value = $match[2];
            if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && str_ends_with($value, $value[0])) {
                $value = stripcslashes(substr($value, 1, -1));
            }

            if ($value !== '') {
                $values[$match[1]] = Text::limit($value, 128);
            }
        }

        return $values;
    }

    private function uname(string $mode): ?string
    {
        if (! function_exists('php_uname')) {
            return null;
        }

        $value = Safely::call(fn () => php_uname($mode));

        return is_string($value) && trim($value) !== '' ? Text::limit(trim($value), 128) : null;
    }
}
