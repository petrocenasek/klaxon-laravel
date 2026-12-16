<?php

namespace Klaxon\Laravel\Console;

use Illuminate\Console\Command;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Transport\Flusher;
use Throwable;

/**
 * klaxon:flush (spec 7.7): processes Klaxon's own queue and the fallback, sends a heartbeat and, when it is due,
 * the status report. The scheduler runs it every minute (30 s limit) - for applications with cron but no worker.
 */
final class FlushCommand extends Command
{
    protected $signature = 'klaxon:flush {--timeout=30 : Maximum number of seconds to process}';

    protected $description = 'Processes the Klaxon queue and the fallback and sends errors to the server';

    public function handle(Flusher $flusher): int
    {
        try {
            $result = $flusher->flush(max(1, (float) $this->option('timeout')), 'schedule');

            $this->line(sprintf(
                'Klaxon: %s - jobs processed %d, sent from the fallback %d, to retry %d, dropped %d%s%s.',
                $result['status'],
                $result['processed'],
                $result['sent'],
                $result['failed'],
                $result['dropped'],
                $result['heartbeat'] ? ', heartbeat sent' : '',
                $result['report'] ? ', status report sent' : '',
            ));
        } catch (Throwable $error) {
            // A sending error must not end up in the application log (and thus in the queue again).
            InternalError::report($error);
        }

        return self::SUCCESS;
    }
}
