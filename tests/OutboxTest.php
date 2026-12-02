<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Klaxon\Laravel\Fallback\Fallback;
use Klaxon\Laravel\Queue\Outbox;
use Klaxon\Laravel\Queue\SendEvents;
use Klaxon\Laravel\Tests\Concerns\InspectsOutbox;
use RuntimeException;

/**
 * In-memory Outbox and queueing (spec 7.3, acceptance criterion 3): a repeat of the same error is only counted,
 * the SendEvents job goes to the application queue only at the end of the request, in batches, to the configured
 * connection and queue. The fallback on disk has a cap and does not get into the application's git.
 */
class OutboxTest extends TestCase
{
    use InspectsOutbox;

    public function test_ten_thousand_identical_exceptions_end_as_one_event_with_the_exact_count(): void
    {
        for ($i = 0; $i < 10000; $i++) {
            report(new RuntimeException('Zakázka nejde uložit'));
        }

        $event = $this->onlyEvent();
        $this->assertSame(10000, $event['count']);
        $this->assertCount(1, $this->queuedJobs(), 'One job, not ten thousand.');
    }

    public function test_a_repeat_moves_the_last_occurrence_and_keeps_the_first(): void
    {
        report(new RuntimeException('Opakuje se'));
        usleep(20_000);
        report(new RuntimeException('Opakuje se'));

        $event = $this->onlyEvent();
        $this->assertSame(2, $event['count']);
        $this->assertGreaterThan($event['first_occurred_at'], $event['occurred_at'], 'Last occurrence moved, first one stayed.');
    }

    public function test_the_job_is_queued_only_at_the_end_of_the_request(): void
    {
        Log::error('Platba selhala');

        Queue::assertNothingPushed();
        $this->assertSame(1, $this->app->make(Outbox::class)->pendingCount());

        // End of the request (terminating) - outside a transaction the error may have rolled back.
        $this->app->terminate();

        Queue::assertPushed(SendEvents::class, 1);
    }

    public function test_many_different_errors_are_split_into_jobs_of_at_most_twenty_five_events(): void
    {
        for ($i = 0; $i < 60; $i++) {
            Log::error("Chyba číslo {$i}", ['klaxon_fingerprint' => "chyba-{$i}"]);
        }

        $jobs = $this->queuedJobs();
        $this->assertSame(60, array_sum(array_map(fn (SendEvents $job) => count($job->events), $jobs)));
        foreach ($jobs as $job) {
            $this->assertLessThanOrEqual(25, count($job->events));
        }
    }

    public function test_the_job_goes_to_the_configured_connection_and_queue(): void
    {
        config()->set('klaxon.queue.name', 'klaxon');
        config()->set('queue.connections.redis-like', ['driver' => 'database', 'connection' => 'testing', 'table' => 'jobs']);
        config()->set('klaxon.queue.connection', 'redis-like');

        report(new RuntimeException('Do vlastní fronty'));
        $this->app->make(Outbox::class)->flush();

        Queue::assertPushedOn('klaxon', SendEvents::class);
        $this->assertSame('redis-like', $this->queuedJobs()[0]->connection);
    }

    public function test_the_fallback_keeps_itself_out_of_the_host_applications_git(): void
    {
        $this->storeFallback([$this->sampleEvent('a')]);

        $this->assertSame("*\n!.gitignore\n", file_get_contents($this->fallbackPath.DIRECTORY_SEPARATOR.'.gitignore'));
    }

    public function test_the_fallback_never_exceeds_its_caps_and_counts_what_was_dropped(): void
    {
        config()->set('klaxon.fallback.max_files', 3);
        $this->app->forgetInstance(Fallback::class);
        $fallback = $this->app->make(Fallback::class);

        for ($i = 0; $i < 5; $i++) {
            $fallback->store([$this->sampleEvent("e{$i}"), $this->sampleEvent("f{$i}")]);
        }

        $this->assertCount(3, $this->fallbackFiles());
        $this->assertSame(6, $fallback->pendingCount());
        $this->assertSame(4, $this->state()['dropped_total']);
    }

    public function test_the_fallback_never_exceeds_the_byte_cap(): void
    {
        config()->set('klaxon.fallback.max_bytes', 3000);
        $this->app->forgetInstance(Fallback::class);
        $fallback = $this->app->make(Fallback::class);

        for ($i = 0; $i < 10; $i++) {
            $fallback->store([$this->sampleEvent("e{$i}", ['message' => str_repeat('x', 900)])]);
        }

        $bytes = array_sum(array_map('filesize', $this->fallbackFiles()));
        $this->assertLessThanOrEqual(3000, $bytes);
        $this->assertGreaterThan(0, $this->state()['dropped_total']);
    }
}
