<?php

namespace Klaxon\Laravel\Transport;

use Klaxon\Laravel\Capture\EventBuilder;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Spool\Spool;
use Klaxon\Laravel\Spool\StateStore;
use Klaxon\Laravel\Support\Text;

/**
 * Tělo heartbeatu (protokol kap. 3) – posílá se při odesílání a vrací se i jako odpověď na šťouchnutí.
 */
final class Heartbeat
{
    public function __construct(
        private readonly Klaxon $klaxon,
        private readonly Spool $spool,
        private readonly StateStore $state,
        private readonly EventBuilder $builder,
    ) {}

    /** @return array<string, mixed> */
    public function payload(): array
    {
        $state = $this->state->read();
        $config = $this->klaxon->config();

        return [
            'sdk' => ['name' => Klaxon::SDK_NAME, 'version' => Klaxon::VERSION],
            'release' => $this->klaxon->release(),
            'environment' => (string) ($config['environment'] ?? 'production'),
            'queue' => [
                'pending' => $this->spool->pendingCount(),
                'dropped_total' => (int) $state['dropped_total'],
                'last_error' => $state['last_error'],
                'last_success_at' => $state['last_success_at'],
                'paused_until' => is_int($state['paused_until']) && $state['paused_until'] > time()
                    ? Text::isoTime($state['paused_until'])
                    : null,
            ],
            'modes' => $this->klaxon->modes(),
            // Kdy který spouštěč naposledy odesílal – server tak pozná, že cron opravdu běží.
            'triggers' => (array) $state['last_flush'],
            'runtime' => $this->builder->runtime(),
        ];
    }
}
