<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Klaxon\Laravel\Fallback\Fallback;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Queue\SendEvents;
use Klaxon\Laravel\Tests\Concerns\InspectsOutbox;
use Mockery;
use RuntimeException;

/**
 * Inviolable rules (spec 7.1, acceptance criteria 1 and 2): the library never throws an exception into the app,
 * does not touch the network during capture, does not loop - not even on a failure of its own job - and an unavailable
 * queue or an unwritable directory does not change the application in any way; at most 1 line in the log.
 */
class NeverThrowsTest extends TestCase
{
    use InspectsOutbox;

    public function test_when_the_queue_cannot_take_the_job_the_events_wait_in_the_fallback_file(): void
    {
        // Typically an unavailable database - an error that must not get lost.
        $dispatcher = Mockery::mock(Dispatcher::class);
        $dispatcher->shouldReceive('dispatch')->andThrow(new RuntimeException('SQLSTATE[HY000] [2002] Connection refused'));
        $this->app->instance(Dispatcher::class, $dispatcher);

        report(new RuntimeException('Databáze neodpovídá'));
        $this->app->make(\Klaxon\Laravel\Queue\Outbox::class)->flush();

        $this->assertSame(['Databáze neodpovídá'], array_column($this->fallbackEvents(), 'message'));
        $this->assertCount(1, $this->internalErrors);
    }

    public function test_a_sync_queue_is_never_used_so_nothing_is_sent_inside_the_request(): void
    {
        Http::preventStrayRequests();
        config()->set('klaxon.queue.connection', 'sync');
        config()->set('queue.connections.sync', ['driver' => 'sync']);

        report(new RuntimeException('Zakázka nejde uložit'));
        $this->app->make(\Klaxon\Laravel\Queue\Outbox::class)->flush();

        Http::assertNothingSent();
        $this->assertCount(1, $this->fallbackEvents(), 'It waits in the fallback for the scheduler or a poke.');
    }

    public function test_an_unwritable_fallback_directory_loses_nothing_else_and_logs_one_line(): void
    {
        // The path leads "through" a regular file - the directory cannot be created on any system.
        $blocker = dirname($this->fallbackPath).DIRECTORY_SEPARATOR.'soubor';
        @mkdir(dirname($blocker), 0775, true);
        file_put_contents($blocker, 'x');
        config()->set('klaxon.fallback.path', $blocker.DIRECTORY_SEPARATOR.'klaxon');
        config()->set('klaxon.queue.connection', 'sync');
        config()->set('queue.connections.sync', ['driver' => 'sync']);
        $this->app->forgetInstance(Fallback::class);
        $this->app->forgetInstance(\Klaxon\Laravel\Queue\Outbox::class);

        for ($i = 0; $i < 20; $i++) {
            report(new RuntimeException('Chyba '.$i));
            Log::error('Ruční chyba '.$i);
        }
        $this->app->make(\Klaxon\Laravel\Queue\Outbox::class)->flush();

        $this->assertCount(1, $this->internalErrors, 'At most one line to error_log() per process.');
        $this->assertStringStartsWith('[klaxon]', $this->internalErrors[0]);
    }

    public function test_capture_never_touches_the_network_even_when_the_server_is_down(): void
    {
        Http::preventStrayRequests();
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $durations = [];
        for ($i = 0; $i < 200; $i++) {
            $started = hrtime(true);
            report(new RuntimeException('Chyba '.$i.' '.str_repeat('x', $i % 7)));
            $durations[] = (hrtime(true) - $started) / 1e6;
        }

        Http::assertNothingSent();
        sort($durations);
        // Spec: capture p99 < 10 ms. In the test with a margin for a slow CI disk.
        $this->assertLessThan(25, $durations[(int) floor(count($durations) * 0.99) - 1], 'capture p99 in ms');
    }

    public function test_a_job_against_a_dead_server_does_not_throw_and_is_released_for_later(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
        report(new RuntimeException('Zakázka nejde uložit'));

        [$job] = $this->runQueuedJobs();

        $job->assertReleased(60);
        $this->assertStringContainsString('connection failed', (string) $this->state()['last_error']);
    }

    public function test_errors_while_sending_and_failures_of_the_own_job_are_not_captured(): void
    {
        $klaxon = $this->app->make(Klaxon::class);

        // Nothing is captured while sending (job, klaxon:flush, poke).
        $klaxon->sending(true);
        Log::error('Chyba uvnitř odesílání');
        $klaxon->sending(false);

        // The worker reports that our own job exceeded attempts or time - that would otherwise create another job.
        $job = Mockery::mock(\Illuminate\Contracts\Queue\Job::class);
        $job->shouldReceive('resolveName')->andReturn(SendEvents::class);
        report(MaxAttemptsExceededException::forJob($job));

        $this->assertSame([], $this->queuedEvents());
    }

    public function test_logging_during_capture_does_not_recurse(): void
    {
        $nested = new class implements Arrayable
        {
            public int $calls = 0;

            public function toArray(): array
            {
                $this->calls++;
                Log::error('Chyba uvnitř zachycení');

                return ['ok' => true];
            }
        };

        Log::error('Vnější chyba', ['data' => $nested]);

        $this->assertSame(1, $nested->calls);
        $this->assertSame('Vnější chyba', $this->onlyEvent()['message']);
    }

    public function test_a_context_value_that_cannot_be_converted_does_not_break_capture(): void
    {
        $broken = new class implements \JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                throw new RuntimeException('Nejde serializovat');
            }
        };
        $resource = fopen('php://memory', 'r');

        // Directly via the event - the host app's Monolog would itself fail on such a context, before the library.
        event(new MessageLogged('error', 'Kontext s potížemi', ['broken' => $broken, 'stream' => $resource, 'inf' => INF]));

        $context = $this->onlyEvent()['context'];
        $this->assertStringContainsString('@anonymous', $context['broken']);
        $this->assertSame('[resource stream]', $context['stream']);
        $this->assertSame('INF', $context['inf']);
        $this->assertSame([], $this->internalErrors);
    }
}
