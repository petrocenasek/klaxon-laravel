<?php

namespace Klaxon\Laravel\Queue;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Klaxon\Laravel\Fallback\Fallback;
use Klaxon\Laravel\Support\InternalError;
use Throwable;

/**
 * Zachycené události čekající v paměti procesu na vložení do fronty (zadání 7.3). Opakování stejné chyby se jen
 * přičte (smyčka s 10 000 stejnými výjimkami = jedna událost s count 10 000). Do fronty aplikace se vloží až na
 * konci požadavku, příkazu nebo úlohy – mimo transakci, kterou chyba mohla zrušit, a bez sítě v požadavku.
 *
 * Když vložení nejde (fronta „sync“, nedostupná databáze nebo Redis), dávka se uloží do záložního souboru.
 */
final class Outbox
{
    /** Víc různých chyb v paměti už nedržet – vložit do fronty hned. */
    public const MAX_PENDING = 50;

    /** Strop jedné úlohy: počet událostí a velikost (kvůli limitům front, např. SQS 256 KB). */
    private const MAX_JOB_EVENTS = 25;

    private const MAX_JOB_BYTES = 200 * 1024;

    /** @var array<string, array<string, mixed>> otisk => událost */
    private array $pending = [];

    private bool $flushing = false;

    private bool $shutdownRegistered = false;

    public function __construct(
        private readonly Application $app,
        private readonly Fallback $fallback,
    ) {}

    /** Opakování chyby, která už v paměti čeká: přičte a vrátí true. */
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

    /** @param  array<string, mixed>  $event  hotová událost (EventBuilder::complete) */
    public function add(string $fingerprint, array $event): void
    {
        $this->pending[$fingerprint] = $event;

        // Fatální chyba ukončí proces bez „terminating“ – zapsat aspoň při vypínání PHP.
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

    /** Vloží čekající události do fronty (po dávkách); co nejde, uloží do zálohy. Nikdy nevyhodí výjimku. */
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
     * Fronta znovu funguje (úloha právě úspěšně odeslala): čekající zálohu vrátit do fronty – bez sítě.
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
     * Jde frontu použít? „sync“ by úlohu spustil hned v požadavku (síť v požadavku, zadání 7.1) a „null“ ji zahodí.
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

    /** Fronta Klaxonu; null = výchozí fronta spojení (zpracuje ji worker aplikace). */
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
            // Typicky nedostupná databáze nebo Redis – přesně ty chyby, které nesmí zmizet.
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
