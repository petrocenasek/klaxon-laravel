<?php

namespace Klaxon\Laravel\Transport;

use Klaxon\Laravel\Capture\EventBuilder;
use Klaxon\Laravel\Fallback\Fallback;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Queue\QueueRunner;
use Klaxon\Laravel\Support\StateStore;
use Klaxon\Laravel\Support\Text;

/**
 * Heartbeat body (protocol ch. 3) - sent while sending and also returned as the response to a poke.
 * "pending" = events in the fallback + jobs in the dedicated Klaxon queue (they cannot be counted in a shared queue).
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
     * @param  int  $inFlight  jobs running now (heartbeat from the SendEvents job) - still queued but already sent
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
            // When each trigger last processed the queue - so the server can tell that cron or poking really runs.
            'triggers' => (array) $state['last_flush'],
            'runtime' => $this->builder->runtime(),
        ];
    }
}
