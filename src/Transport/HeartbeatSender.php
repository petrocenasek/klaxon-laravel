<?php

namespace Klaxon\Laravel\Transport;

use Klaxon\Laravel\Support\StateStore;
use Klaxon\Laravel\Support\Text;

/**
 * Heartbeat nejvýš jednou za 5 minut (zadání 5.9): při odeslání úlohy a při klaxon:flush, i s prázdnou frontou.
 * Odpověď na šťouchnutí je heartbeatem sama (markSent).
 */
final class HeartbeatSender
{
    public const INTERVAL = 300;

    public function __construct(
        private readonly Transport $transport,
        private readonly Heartbeat $heartbeat,
        private readonly StateStore $state,
    ) {}

    public function due(): bool
    {
        $last = $this->state->read()['last_heartbeat_at'];

        return ! is_int($last) || $last <= time() - self::INTERVAL;
    }

    /** @param  int  $inFlight  právě běžící úlohy, které se do čekajících nepočítají */
    public function sendIfDue(?float $timeout = null, int $inFlight = 0): bool
    {
        if (! $this->due()) {
            return false;
        }

        $result = $this->transport->send('/api/v1/heartbeat', $this->heartbeat->payload($inFlight), $timeout);

        if ($result->successful()) {
            $this->markSent();

            return true;
        }

        $this->state->update(function (array $state) use ($result): array {
            $state['last_error'] = $result->describe();
            $state['last_error_at'] = Text::isoTime();
            if ($result->status === 401 || $result->status === 403) {
                $state['paused_until'] = time() + Delivery::PAUSE_ON_KEY_ERROR;
            }

            return $state;
        });

        return false;
    }

    public function markSent(): void
    {
        $this->state->update(function (array $state): array {
            $state['last_heartbeat_at'] = time();

            return $state;
        });
    }
}
