<?php

namespace Klaxon\Laravel\Queue;

use Illuminate\Contracts\Queue\Factory as QueueFactory;
use Klaxon\Laravel\Support\InternalError;
use Throwable;

/**
 * Processing the Klaxon queue without a worker (spec 5.9, 7.4): a poke from the server or the scheduler takes jobs
 * from the dedicated queue (KLAXON_QUEUE, e.g. "klaxon") and runs them in this process until the time runs out.
 *
 * Only a dedicated queue - the shared default application queue would run foreign jobs here (in the poke HTTP request).
 */
final class QueueRunner
{
    public function __construct(
        private readonly QueueFactory $queues,
        private readonly Outbox $outbox,
    ) {}

    /** Does the application have a dedicated Klaxon queue that the poke and the scheduler may process? */
    public function available(): bool
    {
        return $this->outbox->queueUsable() && $this->outbox->queueName() !== null;
    }

    /** @return int how many jobs ran */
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
                    // SendEvents never throws; on success the job is deleted, on an outage it is released.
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

    /** Number of jobs in the dedicated queue (for heartbeat and klaxon:status); null = unknown or a shared queue. */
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
