<?php

namespace Klaxon\Laravel\Transport;

use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Support\StateStore;
use Klaxon\Laravel\Support\Text;

/**
 * Sends a batch to the server and evaluates the response per protocol 2.6 (spec 5.4, 7.4). Shared by the queue
 * job (SendEvents), sending the fallback and klaxon:flush. The state (pause, backoff, last success and error)
 * lives in state.json so that both the heartbeat and klaxon:status can see it.
 */
final class Delivery
{
    /** Sent (2xx). */
    public const SENT = 'sent';

    /** The server rejected the batch so that a retry will not help (400, a single too large event) - dropped. */
    public const DROPPED = 'dropped';

    /** Try later: outage, timeout, 5xx, rate limit (delay = in how many seconds). */
    public const RETRY = 'retry';

    /** Invalid or revoked key (401/403) - sending stops for an hour. */
    public const PAUSED = 'paused';

    public const PAUSE_ON_KEY_ERROR = 3600;

    /** Cap of an uncompressed batch - the server accepts 5 MB, we keep a margin. */
    private const MAX_BATCH_BYTES = 4 * 1024 * 1024;

    public function __construct(
        private readonly Transport $transport,
        private readonly StateStore $state,
    ) {}

    /** May we send now? Returns the seconds until the pause or backoff ends, 0 = yes. */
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
            // An invalid batch or an event that is too large on its own - a retry will not help.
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

        // 5xx, timeout, connection error, unexpected code: retry with a growing delay of 1, 2, 4 ... max 60 min.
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
     * A batch that is too large: send it in halves. When the second half fails, its result is returned -
     * the whole batch is then retried and the server recognises already accepted events by event_id.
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
     * @param  array<string, int>  $add  counters to add to
     * @param  array<string, mixed>  $set  values to set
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
