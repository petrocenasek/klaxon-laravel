<?php

namespace Klaxon\Laravel\Report\Checks;

use Klaxon\Laravel\Report\Backends;
use Klaxon\Laravel\Report\Collector;

/**
 * checks.database (protocol 7.1): the default connection answers "select 1" (probe with a short connect timeout).
 * The driver's error text is never sent - it may carry the host, the database name or the user.
 */
final class DatabaseCheck implements Collector
{
    /** @return array<string, mixed> */
    public function collect(Backends $backends): array
    {
        $probe = $backends->database();

        return match ($probe['reachable']) {
            true => ['status' => 'ok', 'duration_ms' => $probe['duration_ms']],
            false => ['status' => 'fail'],
            null => ['status' => 'unknown'],
        };
    }
}
