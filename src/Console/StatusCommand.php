<?php

namespace Klaxon\Laravel\Console;

use Illuminate\Console\Command;
use Klaxon\Laravel\Fallback\Fallback;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Queue\Outbox;
use Klaxon\Laravel\Queue\QueueRunner;
use Klaxon\Laravel\Support\StateStore;
use Klaxon\Laravel\Support\Text;

/**
 * klaxon:status (zadání 7.7): konfigurace (bez klíče), fronta a záloha, poslední úspěch a chyba, pozastavení
 * a cesty, kterými se fronta zpracovává.
 */
final class StatusCommand extends Command
{
    protected $signature = 'klaxon:status';

    protected $description = 'Ukáže nastavení Klaxonu, frontu a zálohu';

    public function handle(Klaxon $klaxon, Outbox $outbox, QueueRunner $runner, Fallback $fallback, StateStore $store): int
    {
        $config = $klaxon->config();
        $state = $store->read();
        $yes = fn (bool $value): string => $value ? 'ano' : 'ne';
        $queueName = $outbox->queueName();

        $this->table(['Nastavení', 'Hodnota'], [
            ['Zapnuto (KLAXON_ENABLED)', $yes(filter_var($config['enabled'] ?? true, FILTER_VALIDATE_BOOL))],
            ['Server (KLAXON_URL)', (string) ($config['url'] ?? '') ?: '– chybí –'],
            ['Klíč (KLAXON_KEY)', is_string($config['key'] ?? null) && $config['key'] !== '' ? 'nastaven' : '– chybí –'],
            ['Zachytává chyby', $yes($klaxon->active())],
            ['Prostředí', (string) ($config['environment'] ?? '')],
            ['Release', $klaxon->release() ?? '– nezjištěn –'],
            ['Minimální úroveň', (string) ($config['level'] ?? 'warning')],
            ['Uživatel: jméno a e-mail', $yes((bool) ($config['send_user_pii'] ?? false))],
        ]);

        $queued = $runner->size();
        $this->table(['Fronta', 'Hodnota'], [
            ['Spojení', $outbox->connectionName().($outbox->queueUsable() ? '' : ' – nepoužitelné, chyby čekají v záloze')],
            ['Fronta', $queueName ?? 'výchozí fronta spojení (zpracuje worker aplikace)'],
            ['Úloh ve frontě Klaxonu', $queued === null ? '–' : (string) $queued],
            ['Událostí v záloze', (string) $fallback->pendingCount().' ('.$fallback->path().')'],
            ['Zahozené celkem', (string) $state['dropped_total']],
            ['Odeslané celkem', (string) $state['sent_total']],
            ['Poslední úspěch', $state['last_success_at'] ?? '–'],
            ['Poslední chyba', $state['last_error'] !== null ? $state['last_error'].' ('.$state['last_error_at'].')' : '–'],
            ['Pozastaveno do', $this->time($state['paused_until'])],
            ['Další pokus', $this->time($state['next_attempt_at'])],
            ['Poslední heartbeat', $this->time($state['last_heartbeat_at'], future: false)],
        ]);

        $triggers = (array) $state['last_flush'];
        $modes = $klaxon->modes();

        $this->table(['Zpracování fronty', 'Stav', 'Naposledy'], [
            ['worker', in_array('queue', $modes, true) ? 'úlohy SendEvents zpracuje queue:work aplikace'.($queueName !== null ? " (musí poslouchat i frontu {$queueName})" : '') : 'fronta nejde použít', '–'],
            ['schedule', in_array('schedule', $modes, true) ? 'klaxon:flush každou minutu (vyžaduje cron schedule:run)' : 'vypnuto', $triggers['schedule'] ?? '–'],
            ['poke', in_array('poke', $modes, true) ? 'POST /'.ltrim((string) ($config['poke_path'] ?? '_klaxon/flush'), '/') : 'vypnuto (chybí KLAXON_POKE_SECRET)', $triggers['poke'] ?? '–'],
        ]);

        if ($outbox->queueUsable() && $queueName === null && (in_array('poke', $modes, true))) {
            $this->warn('Šťouchnutí a scheduler zpracují jen vlastní frontu. Bez workeru nastavte KLAXON_QUEUE=klaxon.');
        }

        return self::SUCCESS;
    }

    private function time(mixed $timestamp, bool $future = true): string
    {
        if (! is_int($timestamp) || ($future && $timestamp <= time())) {
            return '–';
        }

        return Text::isoTime($timestamp);
    }
}
