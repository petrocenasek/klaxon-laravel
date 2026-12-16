<?php

namespace Klaxon\Laravel\Support;

use Throwable;

/**
 * Sending state in storage/klaxon/state.json (spec 7.4): next attempt, pause, last success and error,
 * counters. Writes under a file lock, reads without a lock.
 */
final class StateStore
{
    public const DEFAULTS = [
        'next_attempt_at' => null,
        'backoff_minutes' => 0,
        'paused_until' => null,
        'last_success_at' => null,
        'last_error' => null,
        'last_error_at' => null,
        'last_heartbeat_at' => null,
        'dropped_total' => 0,
        'sent_total' => 0,
        'last_flush' => [],
        // Status report (ZADANI-STAV 3.2): unix times, the server's interval in minutes, the last error.
        'report_last_success_at' => null,
        'report_last_attempt_at' => null,
        'report_retry_at' => null,
        'report_server_interval' => null,
        'report_last_error' => null,
        'report_last_error_at' => null,
    ];

    public function __construct(private readonly string $file) {}

    /** @return array<string, mixed> */
    public function read(): array
    {
        try {
            if (! is_file($this->file)) {
                return self::DEFAULTS;
            }

            $data = json_decode((string) @file_get_contents($this->file), true);

            return is_array($data) ? array_merge(self::DEFAULTS, $data) : self::DEFAULTS;
        } catch (Throwable) {
            return self::DEFAULTS;
        }
    }

    /**
     * Changes the state under a lock. Returns the new state; on a write error (unwritable disk) returns null.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $change
     * @return array<string, mixed>|null
     */
    public function update(callable $change): ?array
    {
        $directory = dirname($this->file);
        if (! is_dir($directory) && ! @mkdir($directory, 0775, true) && ! is_dir($directory)) {
            return null;
        }

        $handle = @fopen($this->file, 'c+');
        if ($handle === false) {
            return null;
        }

        try {
            if (! flock($handle, LOCK_EX)) {
                return null;
            }

            $current = json_decode((string) stream_get_contents($handle), true);
            $state = $change(is_array($current) ? array_merge(self::DEFAULTS, $current) : self::DEFAULTS);
            $json = (string) json_encode($state, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);

            ftruncate($handle, 0);
            rewind($handle);
            $written = fwrite($handle, $json);
            fflush($handle);
            flock($handle, LOCK_UN);

            return $written === strlen($json) ? $state : null;
        } finally {
            fclose($handle);
        }
    }

    public function increment(string $counter, int $by = 1): void
    {
        $this->update(function (array $state) use ($counter, $by): array {
            $state[$counter] = (int) ($state[$counter] ?? 0) + $by;

            return $state;
        });
    }
}
