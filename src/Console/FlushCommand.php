<?php

namespace Klaxon\Laravel\Console;

use Illuminate\Console\Command;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Transport\Flusher;
use Throwable;

/**
 * klaxon:flush (zadání 7.7): zpracuje vlastní frontu Klaxonu a zálohu, pošle heartbeat. Scheduler ho spouští
 * každou minutu (limit 30 s) – pro aplikace s cronem, ale bez workeru.
 */
final class FlushCommand extends Command
{
    protected $signature = 'klaxon:flush {--timeout=30 : Kolik sekund nejvýš zpracovávat}';

    protected $description = 'Zpracuje frontu Klaxonu a zálohu a pošle chyby na server';

    public function handle(Flusher $flusher): int
    {
        try {
            $result = $flusher->flush(max(1, (float) $this->option('timeout')), 'schedule');

            $this->line(sprintf(
                'Klaxon: %s – úloh zpracováno %d, ze zálohy odesláno %d, k opakování %d, zahozeno %d%s.',
                $result['status'],
                $result['processed'],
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
