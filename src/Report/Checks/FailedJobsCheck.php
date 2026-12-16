<?php

namespace Klaxon\Laravel\Report\Checks;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\Date;
use Klaxon\Laravel\Report\BackendUnavailable;
use Klaxon\Laravel\Report\Backends;
use Klaxon\Laravel\Report\Collector;

/**
 * checks.failed_jobs (protocol 7.1): failed jobs in the last 24 hours and in total - only with a database
 * failed-job provider whose table exists (otherwise the check is left out).
 */
final class FailedJobsCheck implements Collector
{
    public function __construct(private readonly Application $app) {}

    /** @return array<string, mixed>|null */
    public function collect(Backends $backends): ?array
    {
        $config = $this->app->make('config');
        if (! in_array($config->get('queue.failed.driver'), ['database', 'database-uuids'], true)) {
            return null;
        }

        $connection = $config->get('queue.failed.database');
        $table = (string) ($config->get('queue.failed.table') ?: 'failed_jobs');

        try {
            return $backends->withDatabase(is_string($connection) ? $connection : null, function (Connection $database) use ($table): ?array {
                if (! $database->getSchemaBuilder()->hasTable($table)) {
                    return null;
                }

                return [
                    'status' => 'ok',
                    // failed_at is written with Date::now() in the application's time zone - compared the same way.
                    'last_24h' => $database->table($table)->where('failed_at', '>=', Date::now()->subDay())->count(),
                    'total' => $database->table($table)->count(),
                ];
            });
        } catch (BackendUnavailable) {
            return ['status' => 'unknown'];
        }
    }
}
