<?php

namespace Klaxon\Laravel\Report;

use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Support\StateStore;
use Klaxon\Laravel\Support\Text;
use Klaxon\Laravel\Transport\Delivery;
use Klaxon\Laravel\Transport\Transport;
use Klaxon\Laravel\Transport\TransportResult;
use Throwable;

/**
 * Sends the status report when it is due (spec ZADANI-STAV 3.1-3.3, protocol 7.3) - only from Flusher::flush()
 * (scheduler and poke, under the flush lock) and from klaxon:report; never during a user's request or from SendEvents.
 *
 * Interval: KLAXON_REPORT_INTERVAL, else the interval from the server's last answer, else 60 minutes. The attempt is
 * written to state.json before sending - a state that cannot be written means no report (otherwise one would go out
 * every minute). After a failure the next attempt comes in 10 minutes at the earliest; nothing is sent during a pause
 * (401/403) or the events' backoff, nor with less than 2 seconds left before the caller's time limit.
 */
final class ReportSender
{
    public const PATH = '/api/v1/report';

    /** Earliest retry after an outage (5xx, 429 without Retry-After, connection error). */
    public const RETRY_AFTER_FAILURE = 600;

    /** With less time left before the deadline the report waits for the next run. */
    public const MIN_TIME_LEFT = 2.0;

    /** Collecting stops this long before the deadline, so that the request itself still fits. */
    private const SEND_RESERVE = 1.0;

    public function __construct(
        private readonly Klaxon $klaxon,
        private readonly Transport $transport,
        private readonly StateStore $state,
        private readonly ReportBuilder $builder,
    ) {}

    public function config(): ReportConfig
    {
        return ReportConfig::from($this->klaxon->config());
    }

    /**
     * Called by the flusher after the queue, the fallback and the heartbeat.
     *
     * @param  float  $deadline  microtime(true) of the caller's time limit
     * @return bool whether a report was sent and accepted
     */
    public function sendIfDue(float $deadline): bool
    {
        try {
            if (! $this->klaxon->configured() || ! $this->config()->enabled) {
                return false;
            }

            if ($deadline - microtime(true) < self::MIN_TIME_LEFT || ! $this->due()) {
                return false;
            }

            if ($this->recordAttempt() === null) {
                return false;
            }

            return $this->deliver($deadline)->successful();
        } catch (Throwable $error) {
            InternalError::report($error);

            return false;
        }
    }

    /** klaxon:report: send now, regardless of the interval or a pause, and return the server's answer. */
    public function send(float $deadline): TransportResult
    {
        $this->recordAttempt();

        return $this->deliver($deadline);
    }

    /**
     * The report as it would be sent now (klaxon:report --dry-run). Changes no state.
     *
     * @return array<string, mixed>
     */
    public function payload(float $deadline): array
    {
        return $this->builder->build($deadline - self::SEND_RESERVE, $this->interval());
    }

    public function due(?int $now = null): bool
    {
        $now ??= time();
        $state = $this->state->read();

        foreach (['paused_until', 'next_attempt_at'] as $key) {
            if (is_int($state[$key] ?? null) && $state[$key] > $now) {
                return false;
            }
        }

        return $now >= $this->nextAt($state, $now);
    }

    /**
     * When the report becomes due (unix time): the retry time after a failure, otherwise the last success plus
     * the interval. Sent by the first flush (scheduler or poke) after this time.
     *
     * @param  array<string, mixed>|null  $state
     */
    public function nextAt(?array $state = null, ?int $now = null): int
    {
        $now ??= time();
        $state ??= $this->state->read();

        if (is_int($state['report_retry_at'] ?? null)) {
            return $state['report_retry_at'];
        }

        $last = $state['report_last_success_at'] ?? null;

        // Never sent, or the clock went back: due now.
        if (! is_int($last) || $last > $now) {
            return $now;
        }

        return $last + $this->interval($state) * 60;
    }

    /**
     * Minutes between reports: the application's KLAXON_REPORT_INTERVAL, else the server's, else 60.
     *
     * @param  array<string, mixed>|null  $state
     */
    public function interval(?array $state = null): int
    {
        return $this->config()->interval
            ?? ReportConfig::serverInterval(($state ?? $this->state->read())['report_server_interval'] ?? null)
            ?? ReportConfig::DEFAULT_INTERVAL;
    }

    /** Where the interval comes from: application | server | default. */
    public function intervalSource(): string
    {
        if ($this->config()->interval !== null) {
            return 'application';
        }

        return ReportConfig::serverInterval($this->state->read()['report_server_interval'] ?? null) !== null ? 'server' : 'default';
    }

    /** @return array<string, mixed>|null the new state; null = it could not be written */
    private function recordAttempt(): ?array
    {
        $now = time();

        return $this->state->update(function (array $state) use ($now): array {
            $state['report_last_attempt_at'] = $now;
            // Should the process die before the answer, the next attempt comes no sooner than an outage would allow.
            $state['report_retry_at'] = $now + self::RETRY_AFTER_FAILURE;

            return $state;
        });
    }

    private function deliver(float $deadline): TransportResult
    {
        $interval = $this->interval();
        $payload = $this->builder->build($deadline - self::SEND_RESERVE, $interval);

        $result = $this->transport->send(self::PATH, $payload, max(1.0, $deadline - microtime(true)));
        $this->record($result, $interval);

        return $result;
    }

    /** Evaluates the answer per protocol 7.3. */
    private function record(TransportResult $result, int $interval): void
    {
        $now = time();

        $this->state->update(function (array $state) use ($result, $interval, $now): array {
            if ($result->successful()) {
                $server = ReportConfig::serverInterval($result->json['interval_minutes'] ?? null);
                if ($server !== null) {
                    $state['report_server_interval'] = $server;
                }

                $state['report_last_success_at'] = $now;
                $state['report_retry_at'] = null;
                $state['report_last_error'] = null;
                $state['report_last_error_at'] = null;

                return $state;
            }

            $state['report_last_error'] = $result->describe();
            $state['report_last_error_at'] = Text::isoTime();
            $state['report_retry_at'] = match (true) {
                // Unreadable, too large, missing fields, or an older server without reports: a retry will not help soon.
                in_array($result->status, [400, 404, 413, 422], true) => $now + $interval * 60,
                $result->status === 429 => $now + max(1, $result->retryAfter ?? self::RETRY_AFTER_FAILURE),
                default => $now + self::RETRY_AFTER_FAILURE,
            };

            // An invalid or revoked key pauses all sending, as with the heartbeat.
            if ($result->status === 401 || $result->status === 403) {
                $state['paused_until'] = $now + Delivery::PAUSE_ON_KEY_ERROR;
                $state['last_error'] = $result->describe();
                $state['last_error_at'] = Text::isoTime();
            }

            return $state;
        });
    }
}
