<?php

namespace Klaxon\Laravel\Tests\Concerns;

use Illuminate\Support\Facades\Queue;
use Klaxon\Laravel\Fallback\Fallback;
use Klaxon\Laravel\Queue\Outbox;
use Klaxon\Laravel\Queue\SendEvents;
use Klaxon\Laravel\Support\StateStore;

/**
 * What the library captured: SendEvents jobs in the queue (Queue::fake), the fallback on disk and state.json.
 */
trait InspectsOutbox
{
    /**
     * Jobs pushed to the queue. The in-memory Outbox is flushed first - as at the end of a request.
     *
     * @return list<SendEvents>
     */
    protected function queuedJobs(): array
    {
        $this->app->make(Outbox::class)->flush();

        return array_values(Queue::pushed(SendEvents::class)->all());
    }

    /**
     * Runs the pushed jobs as if a worker took them (with faked queue interaction: release is only recorded).
     *
     * @return list<SendEvents>
     */
    protected function runQueuedJobs(): array
    {
        $jobs = $this->queuedJobs();
        foreach ($jobs as $job) {
            $job->withFakeQueueInteractions();
            $this->app->call([$job, 'handle']);
        }

        return $jobs;
    }

    /** @return list<array<string, mixed>> all events from all jobs */
    protected function queuedEvents(): array
    {
        return array_merge([], ...array_map(fn (SendEvents $job) => $job->events, $this->queuedJobs()));
    }

    /** @return array<string, mixed> */
    protected function onlyEvent(): array
    {
        $events = $this->queuedEvents();
        $this->assertCount(1, $events, 'There should be exactly one event in the queue.');

        return $events[0];
    }

    /** @return list<string> fallback files (fallback/ or sending/) */
    protected function fallbackFiles(string $directory = 'fallback'): array
    {
        $files = glob($this->fallbackPath.DIRECTORY_SEPARATOR.$directory.DIRECTORY_SEPARATOR.'*.json') ?: [];
        sort($files);

        return $files;
    }

    /** @return list<array<string, mixed>> */
    protected function fallbackEvents(): array
    {
        $events = [];
        foreach ([...$this->fallbackFiles(), ...$this->fallbackFiles('sending')] as $file) {
            $events = [...$events, ...json_decode((string) file_get_contents($file), true)];
        }

        return $events;
    }

    /** @param  list<array<string, mixed>>  $events */
    protected function storeFallback(array $events): void
    {
        $this->assertTrue($this->app->make(Fallback::class)->store($events), 'Writing to the fallback failed.');
    }

    /** @return array<string, mixed> */
    protected function state(): array
    {
        return (new StateStore($this->fallbackPath.DIRECTORY_SEPARATOR.'state.json'))->read();
    }

    /** @param  array<string, mixed>  $change */
    protected function setState(array $change): void
    {
        (new StateStore($this->fallbackPath.DIRECTORY_SEPARATOR.'state.json'))->update(fn (array $state) => array_merge($state, $change));
    }

    /**
     * A completed event in the protocol shape (as if an earlier error had captured it).
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function sampleEvent(string $name, array $overrides = []): array
    {
        return array_merge([
            'event_id' => '0193d6a2-5f0e-7c1a-9b1e-'.str_pad(substr(md5($name), 0, 12), 12, '0'),
            'occurred_at' => gmdate('Y-m-d\TH:i:s').'.000Z',
            'first_occurred_at' => gmdate('Y-m-d\TH:i:s').'.000Z',
            'count' => 1,
            'level' => 'error',
            'environment' => 'production',
            'release' => '1.0.28',
            'platform' => 'php',
            'fingerprint' => null,
            'message' => 'Chyba '.$name,
        ], $overrides);
    }
}
