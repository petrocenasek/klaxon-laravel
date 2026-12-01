<?php

namespace Klaxon\Laravel\Console;

use Illuminate\Console\Command;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Transport\Flusher;
use Throwable;

/**
 * klaxon:flush (zadání 7.7): odešle lokální frontu. Scheduler ho spouští každou minutu, limit běhu 30 s.
 */
final class FlushCommand extends Command
{
    protected $signature = 'klaxon:flush {--timeout=30 : Kolik sekund nejvýš odesílat}';

    protected $description = 'Odešle lokální frontu chyb na Klaxon';

    public function handle(Flusher $flusher): int
    {
        try {
            $result = $flusher->flush(max(1, (float) $this->option('timeout')), 'schedule');

            $this->line(sprintf(
                'Klaxon: %s – odesláno %d, k opakování %d, zahozeno %d%s.',
                $result['status'],
                $result['sent'],
                $result['failed'],
                $result['dropped'],
                $result['heartbeat'] ? ', heartbeat odeslán' : '',
            ));
        } catch (Throwable $error) {
            // Chyba odesílání nesmí skončit v logu aplikace (a tím zase ve frontě).
            InternalError::report($error);
        }

        return self::SUCCESS;
    }
}
