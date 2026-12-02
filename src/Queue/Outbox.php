<?php

namespace Klaxon\Laravel\Queue;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Klaxon\Laravel\Fallback\Fallback;
use Klaxon\Laravel\Support\InternalError;
use Throwable;

/**
 * Captured events waiting in process memory to be pushed to the queue (spec 7.3). A repeat of the same error is only
 * counted (a loop with 10,000 identical exceptions = one event with count 10,000). They are pushed to the application
 * queue only at the end of the request, command or job - outside a transaction the error may have rolled back, and
 * without network in the request.
 *
 * When pushing is not possible ("sync" queue, database or Redis unavailable), the batch is stored in a fallback file.
 */
final class Outbox
{
    /** Do not keep more distinct errors in memory - push to the queue right away. */
    public const MAX_PENDING = 50;

    /** Cap of a single job: number of events and size (because of queue limits, e.g. SQS 256 KB). */
    private const MAX_JOB_EVENTS = 25;

    private const MAX_JOB_BYTES = 200 * 1024;

    /** @var array<string, array<string, mixed>> fingerprint => event */
    private array $pending = [];

    private bool $flushing = false;

    private bool $shutdownRegistered = false;

    public function __construct(
        private readonly Application $app,
        private readonly Fallback $fallback,
    ) {}

    /** A repeat of an error already waiting in memory: counts it and returns true. */
    public function repeat(string $fingerprint, string $occurredAt): bool
    {
        if (! isset($this->pending[$fingerprint])) {
            return false;
        }

        $event = &$this->pending[$fingerprint];
        $event['count'] = (int) $event['count'] + 1;
        if (strcmp($occurredAt, (string) $event['occurred_at']) > 0) {
            $event['occurred_at'] = $occurredAt;
        }

        return true;
    }

    /** @param  array<string, mixed>  $event  a completed event (EventBuilder::complete) */
    public function add(string $fingerprint, array $event): void
    {
        $this->pending[$fingerprint] = $event;

        // A fatal error ends the process without "terminating" - write at least on PHP shutdown.
        if (! $this->shutdownRegistered) {
            $this->shutdownRegistered = true;
            register_shutdown_function(fn () => $this->flush());
        }

        if (count($this->pending) >= self::MAX_PENDING) {
            $this->flush();
        }
    }

    public function pendingCount(): int
    {
        return count($this->pending);
    }

    /** Pushes waiting events to the queue (in batches); what cannot be pushed goes to the fallback. Never throws. */
    public function flush(): void
    {
        if ($this->flushing || $this->pending === []) {
            return;
        }

        $this->flushing = true;
        $events = array_values($this->pending);
        $this->pending = [];

        try {
            foreach ($this->chunks($events) as $chunk) {
                $this->queue($chunk);
            }
        } catch (Throwable $error) {
            InternalError::report($error);
        } finally {
            $this->flushing = false;
        }
    }

    /**
     * The queue works again (a job just sent successfully): move the waiting fallback back to the queue - no network.
     */
    public function requeueFallback(int $maxFiles = 20): void
    {
        if (! $this->queueUsable()) {
            return;
        }

        foreach ($this->fallback->claim($maxFiles * self::MAX_JOB_EVENTS) as $file => $events) {
            try {
                foreach ($this->chunks($events) as $chunk) {
                    $this->dispatch($chunk);
                }
                $this->fallback->delete([$file]);
            } catch (Throwable $error) {
                $this->fallback->release([$file]);
                InternalError::report($error);

                return;
            }
        }
    }

    /**
     * Can the queue be used? "sync" would run the job right in the request (network in the request, spec 7.1) and
     * "null" discards it.
     */
    public function queueUsable(): bool
    {
        $connection = $this->connectionName();
        $driver = $this->app->make('config')->get("queue.connections.{$connection}.driver");

        return is_string($driver) && ! in_array($driver, ['sync', 'null'], true);
    }

    public function connectionName(): string
    {
        $config = $this->app->make('config');

        return (string) ($config->get('klaxon.queue.connection') ?: $config->get('queue.default', 'sync'));
    }

    /** The Klaxon queue; null = the connection's default queue (processed by the application's worker). */
    public function queueName(): ?string
    {
        $name = $this->app->make('config')->get('klaxon.queue.name');

        return is_string($name) && trim($name) !== '' ? trim($name) : null;
    }

    /** @param  list<array<string, mixed>>  $events */
    private function queue(array $events): void
    {
        if (! $this->queueUsable()) {
            $this->fallback->store($events);

            return;
        }

        try {
            $this->dispatch($events);
        } catch (Throwable $error) {
            // Typically an unavailable database or Redis - exactly the errors that must not get lost.
            InternalError::report($error);
            $this->fallback->store($events);
        }
    }

    /** @param  list<array<string, mixed>>  $events */
    private function dispatch(array $events): void
    {
        $job = (new SendEvents($events))->onConnection($this->connectionName());
        if ($this->queueName() !== null) {
            $job->onQueue($this->queueName());
        }

        $this->app->make(Dispatcher::class)->dispatch($job);
    }

    /**
     * @param  list<array<string, mixed>>  $events
     * @return list<list<array<string, mixed>>>
     */
    private function chunks(array $events): array
    {
        $chunks = [];
        $chunk = [];
        $bytes = 0;

        foreach ($events as $event) {
            $size = strlen((string) json_encode($event, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
            if ($chunk !== [] && (count($chunk) >= self::MAX_JOB_EVENTS || $bytes + $size > self::MAX_JOB_BYTES)) {
                $chunks[] = $chunk;
                $chunk = [];
                $bytes = 0;
            }
            $chunk[] = $event;
            $bytes += $size;
        }

        if ($chunk !== []) {
            $chunks[] = $chunk;
        }

        return $chunks;
    }
}
