<?php

namespace Klaxon\Laravel\Transport;

use Klaxon\Laravel\Fallback\Fallback;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Queue\Outbox;
use Klaxon\Laravel\Queue\QueueRunner;
use Klaxon\Laravel\Report\ReportSender;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Support\StateStore;
use Klaxon\Laravel\Support\Text;
use Throwable;

/**
 * klaxon:flush and the poke (spec 5.9, 7.4) for applications without a worker: processes the dedicated Klaxon queue,
 * sends the fallback (queue unusable: sends it directly; usable: moves it back to the queue) and reports the state.
 * Last comes the status report when it is due (ZADANI-STAV 3.1) - from both triggers, also from a poke, which sends no
 * heartbeat of its own. Only one run at a time (non-blocking lock flush.lock).
 */
final class Flusher
{
    public const STATUS_OK = 'ok';

    public const STATUS_DISABLED = 'disabled';

    public const STATUS_LOCKED = 'locked';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_BACKOFF = 'backoff';

    public const STATUS_ERROR = 'error';

    /** How many fallback events to send in one HTTP request. */
    private const BATCH = 100;

    public function __construct(
        private readonly Klaxon $klaxon,
        private readonly Outbox $outbox,
        private readonly QueueRunner $runner,
        private readonly Fallback $fallback,
        private readonly Delivery $delivery,
        private readonly HeartbeatSender $heartbeat,
        private readonly StateStore $state,
        private readonly ReportSender $report,
    ) {}

    /**
     * @param  float  $timeLimit  seconds; once elapsed, no further job or batch is started
     * @param  string  $trigger  schedule | poke
     * @param  bool  $heartbeat  false = the state is reported otherwise (the poke response is a heartbeat itself)
     * @return array{status: string, processed: int, sent: int, failed: int, dropped: int, heartbeat: bool, report: bool}
     */
    public function flush(float $timeLimit, string $trigger, bool $heartbeat = true): array
    {
        $result = ['status' => self::STATUS_OK, 'processed' => 0, 'sent' => 0, 'failed' => 0, 'dropped' => 0, 'heartbeat' => false, 'report' => false];

        if (! $this->klaxon->configured()) {
            return ['status' => self::STATUS_DISABLED] + $result;
        }

        $lockFile = $this->fallback->path('flush.lock');
        if (! is_dir(dirname($lockFile)) && ! @mkdir(dirname($lockFile), 0775, true) && ! is_dir(dirname($lockFile))) {
            return ['status' => self::STATUS_ERROR] + $result;
        }

        $lock = @fopen($lockFile, 'c');
        if ($lock === false) {
            return ['status' => self::STATUS_ERROR] + $result;
        }

        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return ['status' => self::STATUS_LOCKED] + $result;
        }

        $this->klaxon->sending(true);

        try {
            $deadline = microtime(true) + $timeLimit;
            $this->state->update(function (array $state) use ($trigger): array {
                $state['last_flush'] = array_merge((array) $state['last_flush'], [$trigger => Text::isoTime()]);

                return $state;
            });

            // What this process captured goes to the queue before the queue starts being processed.
            $this->outbox->flush();
            $result['processed'] = $this->runner->run($deadline);
            $result = $this->drainFallback($deadline) + $result;

            if ($heartbeat && $result['status'] === self::STATUS_OK) {
                $result['heartbeat'] = $this->heartbeat->sendIfDue(max(1.0, $deadline - microtime(true)));
            }

            // Pause and backoff are checked by the sender itself (state.json), as is the time left.
            $result['report'] = $this->report->sendIfDue($deadline);

            return $result;
        } catch (Throwable $error) {
            InternalError::report($error);

            return ['status' => self::STATUS_ERROR] + $result;
        } finally {
            $this->klaxon->sending(false);
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{status: string, sent: int, failed: int, dropped: int} */
    private function drainFallback(float $deadline): array
    {
        $this->fallback->recoverStuck(600);
        $result = ['status' => self::STATUS_OK, 'sent' => 0, 'failed' => 0, 'dropped' => 0];

        // The queue works: the fallback belongs in it (the worker or the processing above sends it on the next run).
        if ($this->outbox->queueUsable()) {
            $this->outbox->requeueFallback();
            if (! $this->runner->available()) {
                return $result;
            }
            $this->runner->run($deadline);

            return $result;
        }

        // The queue cannot be used (sync, outage): send directly while the server accepts and there is time.
        $maxAge = (int) ($this->klaxon->config()['fallback']['max_age_days'] ?? 7);
        while (microtime(true) < $deadline) {
            $claimed = $this->fallback->claim(self::BATCH, $maxAge);
            if ($claimed === []) {
                break;
            }

            $events = array_merge(...array_values($claimed));
            $sent = $this->delivery->send($events, max(1.0, $deadline - microtime(true)));
            $result['sent'] += $sent['sent'];
            $result['dropped'] += $sent['dropped'];

            if ($sent['status'] === Delivery::RETRY || $sent['status'] === Delivery::PAUSED) {
                $this->fallback->release(array_keys($claimed));
                $result['failed'] += count($events);
                $result['status'] = $sent['status'] === Delivery::PAUSED ? self::STATUS_PAUSED : self::STATUS_BACKOFF;

                break;
            }

            $this->fallback->delete(array_keys($claimed));
        }

        return $result;
    }
}
