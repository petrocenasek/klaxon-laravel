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
 * Úloha ve frontě aplikace (zadání 7.4): odešle dávku zachycených událostí na server. Spustí ji worker aplikace,
 * scheduler (klaxon:flush) nebo šťouchnutí ze serveru – podle toho, co aplikace má.
 *
 * Nikdy nevyhodí výjimku (žádný záznam ve failed_jobs ani v logu aplikace = žádná rekurze, zadání 7.1):
 * při výpadku serveru se úloha jen odloží (release) s rostoucí prodlevou; události starší 7 dní se zahodí.
 */
final class SendEvents implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /** Neomezeně pokusů – o konci rozhoduje stáří událostí, ne počet pokusů (jinak by worker hlásil chybu). */
    public int $tries = 0;

    /** HTTP má limit 5 s; worker úlohu nezabije ani při pomalé síti. */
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

            // Server události přijal: čekající zálohu vrátit do fronty a ohlásit se, je-li čas.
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
     * Události mladší než $maxAgeDays; starší se zahodí a započítají.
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

    /** Pro výpis fronty (Horizon, queue:monitor): kolik událostí úloha nese. */
    public function displayName(): string
    {
        return 'Klaxon: '.count($this->events).' '.(count($this->events) === 1 ? 'událost' : 'událostí');
    }
}
