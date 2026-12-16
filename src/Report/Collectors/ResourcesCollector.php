<?php

namespace Klaxon\Laravel\Report\Collectors;

use Illuminate\Contracts\Foundation\Application;
use Klaxon\Laravel\Report\Backends;
use Klaxon\Laravel\Report\Collector;
use Klaxon\Laravel\Report\Safely;

/**
 * resources (protocol 7.1) without memory: the disk the application writes to, load average, number of CPUs and
 * the size of storage/logs. Every value on its own; what the platform does not tell is null.
 */
final class ResourcesCollector implements Collector
{
    public function __construct(
        private readonly Application $app,
        /** Filesystem root /proc is read from - "" = the real one, a directory in tests. */
        private readonly string $root = '',
    ) {}

    /** @return array<string, mixed> */
    public function collect(Backends $backends): array
    {
        return [
            'disk' => Safely::call(fn () => $this->disk()),
            'load' => Safely::call(fn () => $this->load()),
            'cpus' => Safely::call(fn () => $this->cpus()),
            'logs_bytes' => Safely::call(fn () => $this->logsBytes()),
        ];
    }

    /**
     * The partition of storage/ - where logs, cache and uploads fill the disk; in a container often its own
     * volume. Falls back to the application root.
     *
     * @return array{total_bytes: int, free_bytes: int}|null
     */
    private function disk(): ?array
    {
        if (! function_exists('disk_total_space') || ! function_exists('disk_free_space')) {
            return null;
        }

        foreach ([$this->app->storagePath(), $this->app->basePath()] as $path) {
            $total = @disk_total_space($path);
            $free = @disk_free_space($path);

            if (is_float($total) && is_float($free) && $total > 0) {
                return ['total_bytes' => (int) $total, 'free_bytes' => (int) $free];
            }
        }

        return null;
    }

    /** @return list<float>|null 1, 5 and 15 minute load average (not available on Windows) */
    private function load(): ?array
    {
        if (! function_exists('sys_getloadavg')) {
            return null;
        }

        $load = @sys_getloadavg();
        if (! is_array($load) || count($load) !== 3) {
            return null;
        }

        return array_map(fn ($value) => round((float) $value, 2), array_values($load));
    }

    private function cpus(): ?int
    {
        $info = Safely::read($this->root.'/proc/cpuinfo', 8 * 1024 * 1024);
        if ($info !== null) {
            $count = preg_match_all('/^processor\s*:/m', $info);

            return is_int($count) && $count > 0 ? $count : null;
        }

        // Windows publishes the count in the process environment (not a value from .env).
        $windows = PHP_OS_FAMILY === 'Windows' ? getenv('NUMBER_OF_PROCESSORS') : false;

        return is_string($windows) && ctype_digit($windows) && (int) $windows > 0 ? (int) $windows : null;
    }

    /** Files directly in storage/logs (not subdirectories). */
    private function logsBytes(): ?int
    {
        $directory = $this->app->storagePath('logs');
        if (! @is_dir($directory)) {
            return null;
        }

        $entries = @scandir($directory);
        if (! is_array($entries)) {
            return null;
        }

        $bytes = 0;
        foreach ($entries as $entry) {
            $file = $directory.DIRECTORY_SEPARATOR.$entry;
            if ($entry === '.' || $entry === '..' || ! @is_file($file)) {
                continue;
            }

            $size = @filesize($file);
            $bytes += is_int($size) ? $size : 0;
        }

        return $bytes;
    }
}
