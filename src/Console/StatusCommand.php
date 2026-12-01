<?php

namespace Klaxon\Laravel\Console;

use Illuminate\Console\Command;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Spool\Spool;
use Klaxon\Laravel\Spool\StateStore;
use Klaxon\Laravel\Support\Text;

/**
 * klaxon:status (zadání 7.7): konfigurace (bez klíče), fronta, poslední úspěch a chyba, pozastavení, režimy odesílání.
 */
final class StatusCommand extends Command
{
    protected $signature = 'klaxon:status';

    protected $description = 'Ukáže nastavení Klaxonu a stav lokální fronty';

    public function handle(Klaxon $klaxon, Spool $spool, StateStore $store): int
    {
        $config = $klaxon->config();
        $state = $store->read();
        $yes = fn (bool $value): string => $value ? 'ano' : 'ne';

        $this->table(['Nastavení', 'Hodnota'], [
            ['Zapnuto (KLAXON_ENABLED)', $yes(filter_var($config['enabled'] ?? true, FILTER_VALIDATE_BOOL))],
            ['Server (KLAXON_URL)', (string) ($config['url'] ?? '') ?: '– chybí –'],
            ['Klíč (KLAXON_KEY)', is_string($config['key'] ?? null) && $config['key'] !== '' ? 'nastaven' : '– chybí –'],
            ['Zachytává chyby', $yes($klaxon->active())],
            ['Prostředí', (string) ($config['environment'] ?? '')],
            ['Release', $klaxon->release() ?? '– nezjištěn –'],
            ['Minimální úroveň', (string) ($config['level'] ?? 'error')],
            ['Uživatel: jméno a e-mail', $yes((bool) ($config['send_user_pii'] ?? false))],
        ]);

        $this->table(['Fronta', 'Hodnota'], [
            ['Adresář', $spool->path()],
            ['Čekající události', (string) $spool->pendingCount()],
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
        $lottery = (int) ($config['lottery'] ?? 0);

        $this->table(['Režim odesílání', 'Stav', 'Naposledy'], [
            ['schedule', in_array('schedule', $modes, true) ? 'klaxon:flush každou minutu (vyžaduje cron schedule:run)' : 'vypnuto', $triggers['schedule'] ?? '–'],
            ['poke', in_array('poke', $modes, true) ? 'POST /'.ltrim((string) ($config['poke_path'] ?? '_klaxon/flush'), '/') : 'vypnuto (chybí KLAXON_POKE_SECRET)', $triggers['poke'] ?? '–'],
            ['lottery', $lottery > 0 ? '1:'.$lottery.' po odpovědi (jen FPM/LiteSpeed/FrankenPHP)' : 'vypnuto', $triggers['lottery'] ?? '–'],
        ]);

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
