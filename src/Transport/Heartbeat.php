<?php

namespace Klaxon\Laravel\Transport;

use Klaxon\Laravel\Capture\EventBuilder;
use Klaxon\Laravel\Fallback\Fallback;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Queue\QueueRunner;
use Klaxon\Laravel\Support\StateStore;
use Klaxon\Laravel\Support\Text;

/**
 * Tělo heartbeatu (protokol kap. 3) – posílá se při odesílání a vrací se i jako odpověď na šťouchnutí.
 * „pending“ = události v záloze + úlohy ve vlastní frontě Klaxonu (ve sdílené frontě aplikace je spočítat nejde).
 */
final class Heartbeat
{
    public function __construct(
        private readonly Klaxon $klaxon,
        private readonly Fallback $fallback,
        private readonly QueueRunner $runner,
        private readonly StateStore $state,
        private readonly EventBuilder $builder,
    ) {}

    /**
     * @param  int  $inFlight  úlohy, které právě běží (heartbeat z úlohy SendEvents) – ve frontě ještě jsou, ale už odešly
     * @return array<string, mixed>
     */
    public function payload(int $inFlight = 0): array
    {
        $state = $this->state->read();
        $config = $this->klaxon->config();
        $queued = $this->runner->size();
        $queued = $queued === null ? null : max(0, $queued - $inFlight);

        return [
            'sdk' => ['name' => Klaxon::SDK_NAME, 'version' => Klaxon::VERSION],
            'release' => $this->klaxon->release(),
            'environment' => (string) ($config['environment'] ?? 'production'),
            'queue' => [
                'pending' => $this->fallback->pendingCount() + (int) $queued,
                'queued_jobs' => $queued,
                'fallback' => $this->fallback->pendingCount(),
                'dropped_total' => (int) $state['dropped_total'],
                'last_error' => $state['last_error'],
                'last_success_at' => $state['last_success_at'],
                'paused_until' => is_int($state['paused_until']) && $state['paused_until'] > time()
                    ? Text::isoTime($state['paused_until'])
                    : null,
            ],
            'modes' => $this->klaxon->modes(),
            // Kdy který spouštěč naposledy zpracoval frontu – server tak pozná, že cron nebo šťouchání opravdu běží.
            'triggers' => (array) $state['last_flush'],
            'runtime' => $this->builder->runtime(),
        ];
    }
}
