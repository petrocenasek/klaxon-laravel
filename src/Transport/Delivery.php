<?php

namespace Klaxon\Laravel\Transport;

use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Support\StateStore;
use Klaxon\Laravel\Support\Text;

/**
 * Odeslání dávky na server a vyhodnocení odpovědi podle protokolu 2.6 (zadání 5.4, 7.4). Společné pro úlohu
 * fronty (SendEvents), odeslání zálohy a klaxon:flush. Stav (pozastavení, prodleva, poslední úspěch a chyba)
 * drží state.json, aby ho viděl heartbeat i klaxon:status.
 */
final class Delivery
{
    /** Odesláno (2xx). */
    public const SENT = 'sent';

    /** Server dávku odmítl tak, že opakování nepomůže (400, jednotlivá příliš velká událost) – zahozeno. */
    public const DROPPED = 'dropped';

    /** Zkusit později: výpadek, timeout, 5xx, rate limit (delay = za kolik sekund). */
    public const RETRY = 'retry';

    /** Neplatný nebo odvolaný klíč (401/403) – odesílání stojí hodinu. */
    public const PAUSED = 'paused';

    public const PAUSE_ON_KEY_ERROR = 3600;

    /** Strop nerozbalené dávky – server přijme 5 MB, necháváme rezervu. */
    private const MAX_BATCH_BYTES = 4 * 1024 * 1024;

    public function __construct(
        private readonly Transport $transport,
        private readonly StateStore $state,
    ) {}

    /** Smí se teď odesílat? Vrátí počet sekund do konce pozastavení nebo prodlevy, 0 = ano. */
    public function waitSeconds(): int
    {
        $state = $this->state->read();
        $now = time();
        $until = max(
            is_int($state['paused_until']) ? $state['paused_until'] : 0,
            is_int($state['next_attempt_at']) ? $state['next_attempt_at'] : 0,
        );

        return max(0, $until - $now);
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return array{status: string, delay: int, sent: int, dropped: int}
     */
    public function send(array $events, ?float $timeout = null): array
    {
        $wait = $this->waitSeconds();
        if ($wait > 0) {
            return ['status' => self::RETRY, 'delay' => $wait, 'sent' => 0, 'dropped' => 0];
        }

        return $this->deliver($events, $timeout);
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return array{status: string, delay: int, sent: int, dropped: int}
     */
    private function deliver(array $events, ?float $timeout): array
    {
        $count = count($events);
        if ($count > 1 && strlen((string) json_encode($events)) > self::MAX_BATCH_BYTES) {
            return $this->halves($events, $timeout);
        }

        $result = $this->transport->send('/api/v1/events', [
            'sdk' => ['name' => Klaxon::SDK_NAME, 'version' => Klaxon::VERSION],
            'events' => $events,
        ], $timeout);

        if ($result->successful()) {
            $this->state->update(function (array $state) use ($count): array {
                $state['last_success_at'] = Text::isoTime();
                $state['last_error'] = null;
                $state['last_error_at'] = null;
                $state['backoff_minutes'] = 0;
                $state['next_attempt_at'] = null;
                $state['paused_until'] = null;
                $state['sent_total'] = (int) $state['sent_total'] + $count;

                return $state;
            });

            return ['status' => self::SENT, 'delay' => 0, 'sent' => $count, 'dropped' => 0];
        }

        if ($result->status === 400 || ($result->status === 413 && $count === 1)) {
            // Nevalidní dávka nebo sama o sobě příliš velká událost – opakování nepomůže.
            $this->recordError($result, ['dropped_total' => $count]);

            return ['status' => self::DROPPED, 'delay' => 0, 'sent' => 0, 'dropped' => $count];
        }

        if ($result->status === 413) {
            return $this->halves($events, $timeout);
        }

        if ($result->status === 401 || $result->status === 403) {
            $this->recordError($result, set: ['paused_until' => time() + self::PAUSE_ON_KEY_ERROR]);

            return ['status' => self::PAUSED, 'delay' => self::PAUSE_ON_KEY_ERROR, 'sent' => 0, 'dropped' => 0];
        }

        if ($result->status === 429) {
            $delay = max(1, $result->retryAfter ?? 60);
            $this->recordError($result, set: ['next_attempt_at' => time() + $delay]);

            return ['status' => self::RETRY, 'delay' => $delay, 'sent' => 0, 'dropped' => 0];
        }

        // 5xx, timeout, chyba spojení, nečekaný kód: opakovat s rostoucí prodlevou 1, 2, 4 … max 60 min.
        $state = $this->state->update(function (array $state) use ($result): array {
            $minutes = (int) $state['backoff_minutes'] > 0 ? min(60, (int) $state['backoff_minutes'] * 2) : 1;
            $state['backoff_minutes'] = $minutes;
            $state['next_attempt_at'] = time() + $minutes * 60;
            $state['last_error'] = $result->describe();
            $state['last_error_at'] = Text::isoTime();

            return $state;
        });

        return ['status' => self::RETRY, 'delay' => (int) ($state['backoff_minutes'] ?? 1) * 60, 'sent' => 0, 'dropped' => 0];
    }

    /**
     * Příliš velká dávka: poslat po polovinách. Když druhá polovina neprojde, vrací se její výsledek –
     * opakuje se pak celá dávka a server pozná už přijaté události podle event_id.
     *
     * @param  list<array<string, mixed>>  $events
     * @return array{status: string, delay: int, sent: int, dropped: int}
     */
    private function halves(array $events, ?float $timeout): array
    {
        $total = ['status' => self::SENT, 'delay' => 0, 'sent' => 0, 'dropped' => 0];
        foreach (array_chunk($events, (int) ceil(count($events) / 2)) as $half) {
            $result = $this->deliver($half, $timeout);
            $total['sent'] += $result['sent'];
            $total['dropped'] += $result['dropped'];
            if ($result['status'] === self::RETRY || $result['status'] === self::PAUSED) {
                return ['status' => $result['status'], 'delay' => $result['delay']] + $total;
            }
        }

        return $total;
    }

    /**
     * @param  array<string, int>  $add  počítadla k přičtení
     * @param  array<string, mixed>  $set  hodnoty k nastavení
     */
    private function recordError(TransportResult $result, array $add = [], array $set = []): void
    {
        $this->state->update(function (array $state) use ($result, $add, $set): array {
            foreach ($add as $key => $value) {
                $state[$key] = (int) ($state[$key] ?? 0) + $value;
            }

            $state['last_error'] = $result->describe();
            $state['last_error_at'] = Text::isoTime();

            return array_merge($state, $set);
        });
    }
}
