<?php

namespace Klaxon\Laravel\Transport;

use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Spool\Spool;
use Klaxon\Laravel\Spool\StateStore;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Support\Text;
use Throwable;

/**
 * Odeslání lokální fronty (zadání 7.4). Běží vždy jen jednou naráz (neblokující zámek flush.lock), dávky
 * po max 100 událostech, podle odpovědi serveru maže, vrací do fronty nebo zahazuje (protokol 2.6).
 * Spouští ho scheduler, šťouchnutí ze serveru nebo loterie po odpovědi.
 */
final class Flusher
{
    public const STATUS_OK = 'ok';

    public const STATUS_DISABLED = 'disabled';

    public const STATUS_LOCKED = 'locked';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_BACKOFF = 'backoff';

    public const STATUS_ERROR = 'error';

    /** Strop nerozbalené dávky – server přijme 5 MB, necháváme rezervu. */
    private const MAX_BATCH_BYTES = 4 * 1024 * 1024;

    private const HEARTBEAT_INTERVAL = 300;

    private const PAUSE_ON_KEY_ERROR = 3600;

    /** @var array{sent: int, failed: int, dropped: int} */
    private array $counts = ['sent' => 0, 'failed' => 0, 'dropped' => 0];

    private bool $sendHeartbeat = true;

    private float $deadline = 0.0;

    public function __construct(
        private readonly Klaxon $klaxon,
        private readonly Spool $spool,
        private readonly StateStore $state,
        private readonly Transport $transport,
        private readonly Heartbeat $heartbeat,
        private readonly int $batchSize = 100,
        private readonly int $maxAgeDays = 7,
    ) {}

    /**
     * @param  float  $timeLimit  sekundy; po vypršení se další dávka už nezačne
     * @param  string  $trigger  schedule | poke | lottery
     * @param  bool  $heartbeat  false = stav se ohlásí jinak (odpověď na šťouchnutí je sama heartbeatem)
     * @return array{status: string, sent: int, failed: int, dropped: int, heartbeat: bool}
     */
    public function flush(float $timeLimit, string $trigger, bool $heartbeat = true): array
    {
        $this->sendHeartbeat = $heartbeat;
        $this->counts = ['sent' => 0, 'failed' => 0, 'dropped' => 0];

        if (! $this->klaxon->configured()) {
            return $this->result(self::STATUS_DISABLED);
        }

        $lockFile = $this->spool->path('flush.lock');
        if (! is_dir(dirname($lockFile)) && ! @mkdir(dirname($lockFile), 0775, true) && ! is_dir(dirname($lockFile))) {
            return $this->result(self::STATUS_ERROR);
        }

        $lock = @fopen($lockFile, 'c');
        if ($lock === false) {
            return $this->result(self::STATUS_ERROR);
        }

        if (! flock($lock, LOCK_EX | LOCK_NB)) {
            fclose($lock);

            return $this->result(self::STATUS_LOCKED);
        }

        try {
            return $this->run(microtime(true) + $timeLimit, $trigger);
        } catch (Throwable $error) {
            InternalError::report($error);

            return $this->result(self::STATUS_ERROR);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @return array{status: string, sent: int, failed: int, dropped: int, heartbeat: bool} */
    private function run(float $deadline, string $trigger): array
    {
        $this->deadline = $deadline;
        $this->spool->flushPending();
        $this->spool->recoverStuck(600);

        $state = $this->state->update(function (array $state) use ($trigger): array {
            $state['last_flush'] = array_merge((array) $state['last_flush'], [$trigger => Text::isoTime()]);

            return $state;
        }) ?? $this->state->read();

        $now = time();

        if (is_int($state['paused_until']) && $state['paused_until'] > $now) {
            return $this->result(self::STATUS_PAUSED);
        }

        if (is_int($state['next_attempt_at']) && $state['next_attempt_at'] > $now) {
            return $this->result(self::STATUS_BACKOFF);
        }

        $status = self::STATUS_OK;

        while (microtime(true) < $deadline) {
            $batch = $this->spool->claim($this->batchSize, self::MAX_BATCH_BYTES, $this->maxAgeDays);
            $this->counts['dropped'] += $batch['dropped'];

            if ($batch['files'] === []) {
                break;
            }

            $status = $this->send($batch['files']);
            if ($status !== self::STATUS_OK) {
                break;
            }
        }

        $heartbeat = false;
        if ($status === self::STATUS_OK && $this->sendHeartbeat) {
            $heartbeat = $this->heartbeatIfDue();
        }

        return $this->result($status, $heartbeat);
    }

    /**
     * Pošle jednu dávku a podle odpovědi naloží se soubory. Vrací STATUS_OK, když se smí pokračovat další dávkou.
     *
     * @param  array<string, array<string, mixed>>  $files  cesta v sending/ => událost
     */
    private function send(array $files): string
    {
        $result = $this->transport->send('/api/v1/events', [
            'sdk' => ['name' => Klaxon::SDK_NAME, 'version' => Klaxon::VERSION],
            'events' => array_values($files),
        ], $this->remaining());

        $count = count($files);

        if ($result->successful()) {
            $this->spool->delete(array_keys($files));
            $this->counts['sent'] += $count;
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

            return self::STATUS_OK;
        }

        if ($result->status === 400) {
            // Nevalidní dávka – opakování nepomůže.
            $this->spool->delete(array_keys($files));
            $this->counts['dropped'] += $count;
            $this->recordError($result, ['dropped_total' => $count]);

            return self::STATUS_OK;
        }

        if ($result->status === 413) {
            if ($count === 1) {
                $this->spool->delete(array_keys($files));
                $this->counts['dropped']++;
                $this->recordError($result, ['dropped_total' => 1]);

                return self::STATUS_OK;
            }

            $halves = array_chunk($files, (int) ceil($count / 2), true);
            foreach ($halves as $index => $half) {
                $status = $this->send($half);
                if ($status !== self::STATUS_OK) {
                    foreach (array_slice($halves, $index + 1) as $rest) {
                        $this->spool->release(array_keys($rest));
                        $this->counts['failed'] += count($rest);
                    }

                    return $status;
                }
            }

            return self::STATUS_OK;
        }

        $this->spool->release(array_keys($files));
        $this->counts['failed'] += $count;

        if ($result->status === 401 || $result->status === 403) {
            $this->recordError($result, set: ['paused_until' => time() + self::PAUSE_ON_KEY_ERROR]);

            return self::STATUS_PAUSED;
        }

        if ($result->status === 429) {
            $this->recordError($result, set: ['next_attempt_at' => time() + max(1, $result->retryAfter ?? 60)]);

            return self::STATUS_BACKOFF;
        }

        // 5xx, timeout, chyba spojení, nečekaný kód: opakovat s rostoucí prodlevou 1, 2, 4 … max 60 min.
        $this->state->update(function (array $state) use ($result): array {
            $minutes = (int) $state['backoff_minutes'] > 0 ? min(60, (int) $state['backoff_minutes'] * 2) : 1;
            $state['backoff_minutes'] = $minutes;
            $state['next_attempt_at'] = time() + $minutes * 60;
            $state['last_error'] = $result->describe();
            $state['last_error_at'] = Text::isoTime();

            return $state;
        });

        return self::STATUS_BACKOFF;
    }

    /** Heartbeat nejvýš jednou za 5 minut, i s prázdnou frontou (zadání 5.9). */
    private function heartbeatIfDue(): bool
    {
        $last = $this->state->read()['last_heartbeat_at'];
        if (is_int($last) && $last > time() - self::HEARTBEAT_INTERVAL) {
            return false;
        }

        $result = $this->transport->send('/api/v1/heartbeat', $this->heartbeat->payload(), $this->remaining());

        if ($result->successful()) {
            $this->state->update(function (array $state): array {
                $state['last_heartbeat_at'] = time();

                return $state;
            });

            return true;
        }

        if ($result->status === 401 || $result->status === 403) {
            $this->recordError($result, set: ['paused_until' => time() + self::PAUSE_ON_KEY_ERROR]);
        } else {
            $this->recordError($result);
        }

        return false;
    }

    /** Poznamená, že stav už byl ohlášen (odpověď na šťouchnutí platí na serveru jako heartbeat). */
    public function markHeartbeat(): void
    {
        $this->state->update(function (array $state): array {
            $state['last_heartbeat_at'] = time();

            return $state;
        });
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

    /** Zbývající čas běhu pro jeden HTTP požadavek (loterie 2 s, šťouchnutí 5 s); aspoň 1 s. */
    private function remaining(): float
    {
        return max(1.0, $this->deadline - microtime(true));
    }

    /** @return array{status: string, sent: int, failed: int, dropped: int, heartbeat: bool} */
    private function result(string $status, bool $heartbeat = false): array
    {
        return ['status' => $status] + $this->counts + ['heartbeat' => $heartbeat];
    }
}
