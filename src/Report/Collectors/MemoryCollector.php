<?php

namespace Klaxon\Laravel\Report\Collectors;

use Klaxon\Laravel\Report\Backends;
use Klaxon\Laravel\Report\Collector;
use Klaxon\Laravel\Report\Safely;

/**
 * resources.memory (protocol 7.1): total and available memory from /proc/meminfo; in a container the cgroup limit
 * (v2 memory.max, v1 memory.limit_in_bytes) when it is lower, with available = limit - (usage - inactive file cache),
 * as `docker stats` counts it. Without /proc (Windows, macOS, open_basedir) null.
 */
final class MemoryCollector implements Collector
{
    /** cgroup v1 writes "no limit" as a huge number (PAGE_COUNTER_MAX), anything above this means unlimited. */
    private const UNLIMITED = 1 << 60;

    public function __construct(
        /** Filesystem root /proc and /sys are read from - "" = the real one, a directory in tests. */
        private readonly string $root = '',
    ) {}

    /** @return array{total_bytes: int, available_bytes: int}|null */
    public function collect(Backends $backends): ?array
    {
        $info = $this->meminfo();
        if (! isset($info['MemTotal'])) {
            return null;
        }

        $total = $info['MemTotal'];
        $available = $info['MemAvailable']
            // Kernels before 3.14 have no MemAvailable.
            ?? ($info['MemFree'] ?? 0) + ($info['Buffers'] ?? 0) + ($info['Cached'] ?? 0);

        $cgroup = Safely::call(fn () => $this->cgroup());
        if ($cgroup !== null && $cgroup['limit'] < $total) {
            $total = $cgroup['limit'];
            $available = $cgroup['usage'] === null
                ? min($available, $total)
                : min($available, max(0, $total - max(0, $cgroup['usage'] - $cgroup['inactive'])));
        }

        return ['total_bytes' => $total, 'available_bytes' => max(0, min($available, $total))];
    }

    /** @return array<string, int> field => bytes */
    private function meminfo(): array
    {
        $content = Safely::read($this->root.'/proc/meminfo', 256 * 1024);
        if ($content === null) {
            return [];
        }

        preg_match_all('/^(\w+):\s+(\d+)\s*kB/m', $content, $matches, PREG_SET_ORDER);

        $values = [];
        foreach ($matches as $match) {
            $values[$match[1]] = (int) $match[2] * 1024;
        }

        return $values;
    }

    /** @return array{limit: int, usage: int|null, inactive: int}|null */
    private function cgroup(): ?array
    {
        $membership = Safely::read($this->root.'/proc/self/cgroup', 64 * 1024) ?? '';
        $v2Path = preg_match('/^0::(\S*)$/m', $membership, $match) === 1 ? rtrim($match[1], '/') : '';
        $v1Path = preg_match('/^\d+:(?:[^:]*,)?memory(?:,[^:]*)?:(\S*)$/m', $membership, $match) === 1 ? rtrim($match[1], '/') : '';

        // cgroup v2 - the process's own group (host cgroup namespace) or the root of a private namespace.
        foreach (array_unique([$v2Path, '']) as $path) {
            $directory = $this->root.'/sys/fs/cgroup'.$path;
            $limit = $this->number(Safely::readLine($directory.'/memory.max'));
            if ($limit !== null) {
                return $limit >= self::UNLIMITED ? null : [
                    'limit' => $limit,
                    'usage' => $this->number(Safely::readLine($directory.'/memory.current')),
                    'inactive' => $this->stat($directory.'/memory.stat', ['inactive_file']),
                ];
            }
        }

        // cgroup v1.
        foreach (array_unique([$v1Path, '']) as $path) {
            $directory = $this->root.'/sys/fs/cgroup/memory'.$path;
            $limit = $this->number(Safely::readLine($directory.'/memory.limit_in_bytes'));
            if ($limit !== null) {
                return $limit >= self::UNLIMITED ? null : [
                    'limit' => $limit,
                    'usage' => $this->number(Safely::readLine($directory.'/memory.usage_in_bytes')),
                    'inactive' => $this->stat($directory.'/memory.stat', ['total_inactive_file', 'inactive_file']),
                ];
            }
        }

        return null;
    }

    /** "max" (v2 without a limit) = unlimited; anything that is not a whole number = unknown. */
    private function number(?string $value): ?int
    {
        if ($value === 'max') {
            return self::UNLIMITED;
        }

        if ($value === null || ! ctype_digit($value)) {
            return null;
        }

        // Values beyond PHP_INT_MAX are "unlimited" anyway.
        return strlen($value) > 18 ? self::UNLIMITED : (int) $value;
    }

    /** @param  list<string>  $keys  first one present wins */
    private function stat(string $file, array $keys): int
    {
        $content = Safely::read($file, 256 * 1024) ?? '';
        foreach ($keys as $key) {
            if (preg_match('/^'.preg_quote($key, '/').'\s+(\d+)$/m', $content, $match) === 1) {
                return (int) $match[1];
            }
        }

        return 0;
    }
}
