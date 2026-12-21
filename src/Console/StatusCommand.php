<?php

namespace Klaxon\Laravel\Console;

use Illuminate\Console\Command;
use Klaxon\Laravel\Fallback\Fallback;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Queue\Outbox;
use Klaxon\Laravel\Queue\QueueRunner;
use Klaxon\Laravel\Report\ReportSender;
use Klaxon\Laravel\Support\Intervals;
use Klaxon\Laravel\Support\StateStore;
use Klaxon\Laravel\Support\Text;

/**
 * klaxon:status (spec 7.7): configuration (without the key), queue and fallback, last success and error, pause
 * and the ways the queue gets processed; the status report: enabled, interval, last and next report (ZADANI-STAV 3).
 */
final class StatusCommand extends Command
{
    protected $signature = 'klaxon:status';

    protected $description = 'Shows the Klaxon configuration, the queue and the fallback';

    public function handle(Klaxon $klaxon, Outbox $outbox, QueueRunner $runner, Fallback $fallback, StateStore $store, ReportSender $report): int
    {
        $config = $klaxon->config();
        $state = $store->read();
        $yes = fn (bool $value): string => $value ? 'yes' : 'no';
        $queueName = $outbox->queueName();

        $this->table(['Setting', 'Value'], [
            ['Enabled (KLAXON_ENABLED)', $yes(filter_var($config['enabled'] ?? true, FILTER_VALIDATE_BOOL))],
            ['Server (KLAXON_URL)', (string) ($config['url'] ?? '') ?: '- missing -'],
            ['Key (KLAXON_KEY)', is_string($config['key'] ?? null) && $config['key'] !== '' ? 'set' : '- missing -'],
            ['Capturing errors', $yes($klaxon->active())],
            ['Environment', (string) ($config['environment'] ?? '')],
            ['Release', $klaxon->release() ?? '- not detected -'],
            ['Minimum level', (string) ($config['level'] ?? 'warning')],
            ['User: name and e-mail', $yes((bool) ($config['send_user_pii'] ?? false))],
        ]);

        $queued = $runner->size();
        $this->table(['Queue', 'Value'], [
            ['Connection', $outbox->connectionName().($outbox->queueUsable() ? '' : ' - unusable, errors wait in the fallback')],
            ['Queue', $queueName ?? "the connection's default queue (processed by the application's worker)"],
            ['Jobs in the Klaxon queue', $queued === null ? '-' : (string) $queued],
            ['Events in the fallback', (string) $fallback->pendingCount().' ('.$fallback->path().')'],
            ['Dropped in total', (string) $state['dropped_total']],
            ['Sent in total', (string) $state['sent_total']],
            ['Last success', $state['last_success_at'] ?? '-'],
            ['Last error', $state['last_error'] !== null ? $state['last_error'].' ('.$state['last_error_at'].')' : '-'],
            ['Paused until', $this->time($state['paused_until'])],
            ['Next attempt', $this->time($state['next_attempt_at'])],
            ['Last heartbeat', $this->time($state['last_heartbeat_at'], future: false)],
            ['Heartbeat (KLAXON_HEARTBEAT_INTERVAL)', 'at most '.Intervals::describe(Intervals::heartbeatMinutes())],
        ]);

        $triggers = (array) $state['last_flush'];
        $modes = $klaxon->modes();

        $this->table(['Queue processing', 'State', 'Last run'], [
            ['worker', in_array('queue', $modes, true) ? "the application's queue:work processes SendEvents jobs".($queueName !== null ? " (it must also listen to the {$queueName} queue)" : '') : 'the queue cannot be used', '-'],
            ['schedule', in_array('schedule', $modes, true) ? 'klaxon:flush '.Intervals::describe(Intervals::flushMinutes()).' (KLAXON_FLUSH_INTERVAL, needs cron schedule:run)' : 'off', $triggers['schedule'] ?? '-'],
            ['poke', in_array('poke', $modes, true) ? 'POST /'.ltrim((string) ($config['poke_path'] ?? '_klaxon/flush'), '/') : 'off (KLAXON_POKE_SECRET missing)', $triggers['poke'] ?? '-'],
        ]);

        if ($outbox->queueUsable() && $queueName === null && (in_array('poke', $modes, true))) {
            $this->warn('Poke and scheduler process only a dedicated queue. Without a worker set KLAXON_QUEUE=klaxon.');
        }

        $this->reportTable($report, $state, $modes);

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  list<string>  $modes
     */
    private function reportTable(ReportSender $report, array $state, array $modes): void
    {
        $enabled = $report->config()->enabled;
        $sources = [
            'application' => 'KLAXON_REPORT_INTERVAL',
            'server' => 'project settings in Klaxon',
            'default' => 'default',
        ];

        $next = '-';
        if ($enabled && ! in_array('schedule', $modes, true) && ! in_array('poke', $modes, true)) {
            $next = 'never - it goes out only with klaxon:flush (scheduler) or a poke';
        } elseif ($enabled) {
            $due = max(
                $report->nextAt($state),
                is_int($state['paused_until']) ? $state['paused_until'] : 0,
                is_int($state['next_attempt_at']) ? $state['next_attempt_at'] : 0,
            );
            $next = $due <= time() ? 'with the next klaxon:flush or poke' : Text::isoTime($due);
        }

        $error = $state['report_last_error'] ?? null;

        $this->table(['Status report', 'Value'], [
            ['Enabled (KLAXON_REPORT)', $enabled ? 'yes' : 'no'],
            ['Interval', $report->interval($state).' min ('.$sources[$report->intervalSource()].')'],
            ['Last report', $this->time($state['report_last_success_at'] ?? null, future: false)],
            ['Next report', $next],
            ['Last report error', is_string($error) ? $error.' ('.$state['report_last_error_at'].')' : '-'],
        ]);
    }

    private function time(mixed $timestamp, bool $future = true): string
    {
        if (! is_int($timestamp) || ($future && $timestamp <= time())) {
            return '-';
        }

        return Text::isoTime($timestamp);
    }
}
