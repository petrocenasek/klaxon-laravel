<?php

namespace Klaxon\Laravel\Queue;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Klaxon\Laravel\Support\InternalError;
use Throwable;

/**
 * Zpracování fronty Klaxonu bez workeru (zadání 5.9, 7.4): šťouchnutí ze serveru nebo scheduler vezme úlohy
 * z vlastní fronty (KLAXON_QUEUE, např. „klaxon“) a spustí je v tomto procesu do vypršení času.
 *
 * Jen vlastní fronta – sdílená výchozí fronta aplikace by tu spouštěla cizí úlohy (v HTTP požadavku šťouchnutí).
 */
final class QueueRunner
{
    public function __construct(
        private readonly QueueFactory $queues,
        private readonly Outbox $outbox,
    ) {}

    /** Má aplikace vlastní frontu Klaxonu, kterou smí zpracovat šťouchnutí a scheduler? */
    public function available(): bool
    {
        return $this->outbox->queueUsable() && $this->outbox->queueName() !== null;
    }

    /** @return int kolik úloh proběhlo */
    public function run(float $deadline): int
    {
        if (! $this->available()) {
            return 0;
        }

        $processed = 0;

        try {
            $queue = $this->queues->connection($this->outbox->connectionName());
            $name = (string) $this->outbox->queueName();

            while (microtime(true) < $deadline && ($job = $queue->pop($name)) !== null) {
                try {
                    // SendEvents výjimky nevyhazuje; po úspěchu se úloha smaže, při výpadku odloží (release).
                    $job->fire();
                } catch (Throwable $error) {
                    InternalError::report($error);
                    if (! $job->isDeletedOrReleased()) {
                        $job->release(300);
                    }
                }
                $processed++;
            }
        } catch (Throwable $error) {
            InternalError::report($error);
        }

        return $processed;
    }

    /** Počet úloh ve vlastní frontě (pro heartbeat a klaxon:status); null = nejde zjistit nebo sdílená fronta. */
    public function size(): ?int
    {
        if (! $this->available()) {
            return null;
        }

        try {
            return $this->queues->connection($this->outbox->connectionName())->size((string) $this->outbox->queueName());
        } catch (Throwable) {
            return null;
        }
    }
}
