<?php

namespace Klaxon\Laravel\Queue;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Support\StateStore;
use Klaxon\Laravel\Transport\Delivery;
use Klaxon\Laravel\Transport\HeartbeatSender;
use Throwable;

/**
 * Job in the application queue (spec 7.4): sends a batch of captured events to the server. It is run by the
 * application's worker, the scheduler (klaxon:flush) or a poke from the server - depending on what the app has.
 *
 * Never throws (no record in failed_jobs or in the application log = no recursion, spec 7.1): when the server
 * is down the job is only released with a growing delay; events older than 7 days are dropped.
 */
final class SendEvents implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /** Unlimited attempts - event age decides the end, not the attempt count (else the worker reports an error). */
    public int $tries = 0;

    /** HTTP has a 5 s limit; the worker does not kill the job even on a slow network. */
    public int $timeout = 60;

    public bool $failOnTimeout = false;

    /** @param  list<array<string, mixed>>  $events */
    public function __construct(public array $events) {}

    public function handle(Klaxon $klaxon, Delivery $delivery, StateStore $state, Outbox $outbox, HeartbeatSender $heartbeat): void
    {
        $klaxon->sending(true);

        try {
            if (! $klaxon->configured()) {
                return;
            }

            $events = $this->fresh((int) ($klaxon->config()['fallback']['max_age_days'] ?? 7), $state);
            if ($events === []) {
                return;
            }

            $result = $delivery->send($events);
            if ($result['status'] === Delivery::RETRY || $result['status'] === Delivery::PAUSED) {
                $this->release(max(1, $result['delay']));

                return;
            }

            // The server accepted the events: move the waiting fallback back to the queue and check in if it is time.
            if ($result['status'] === Delivery::SENT) {
                $outbox->requeueFallback();
                $heartbeat->sendIfDue(inFlight: $this->job !== null ? 1 : 0);
            }
        } catch (Throwable $error) {
            InternalError::report($error);
            $this->release(300);
        } finally {
            $klaxon->sending(false);
        }
    }

    /**
     * Events younger than $maxAgeDays; older ones are dropped and counted.
     *
     * @return list<array<string, mixed>>
     */
    private function fresh(int $maxAgeDays, StateStore $state): array
    {
        $cutoff = time() - $maxAgeDays * 86400;
        $fresh = array_values(array_filter($this->events, fn (array $event) => strtotime((string) ($event['occurred_at'] ?? '')) >= $cutoff));

        if (count($fresh) < count($this->events)) {
            $state->increment('dropped_total', count($this->events) - count($fresh));
        }

        return $fresh;
    }

    /** For queue listings (Horizon, queue:monitor): how many events the job carries. */
    public function displayName(): string
    {
        return 'Klaxon: '.count($this->events).' '.(count($this->events) === 1 ? 'event' : 'events');
    }
}
