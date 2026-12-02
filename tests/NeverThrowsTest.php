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
 * Nepřekročitelná pravidla (zadání 7.1, akceptační kritéria 1 a 2): knihovna nikdy nevyhodí výjimku do aplikace,
 * při zachycení nesahá na síť, nezacyklí se – ani na chybě vlastní úlohy – a nedostupná fronta nebo nezapisovatelný
 * adresář aplikaci nijak nezmění; v logu nejvýš 1 řádek.
 */
class NeverThrowsTest extends TestCase
{
    use InspectsOutbox;

    public function test_when_the_queue_cannot_take_the_job_the_events_wait_in_the_fallback_file(): void
    {
        // Typicky nedostupná databáze – chyba, která nesmí zmizet.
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
        $this->assertCount(1, $this->fallbackEvents(), 'Počká v záloze na scheduler nebo šťouchnutí.');
    }

    public function test_an_unwritable_fallback_directory_loses_nothing_else_and_logs_one_line(): void
    {
        // Cesta vede „skrz“ obyčejný soubor – adresář nejde vytvořit na žádném systému.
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

        $this->assertCount(1, $this->internalErrors, 'Za proces nejvýš jeden řádek do error_log().');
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
        // Zadání: zachycení p99 < 10 ms. V testu s rezervou na pomalý disk CI.
        $this->assertLessThan(25, $durations[(int) floor(count($durations) * 0.99) - 1], 'p99 zachycení v ms');
    }

    public function test_a_job_against_a_dead_server_does_not_throw_and_is_released_for_later(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
        report(new RuntimeException('Zakázka nejde uložit'));

        [$job] = $this->runQueuedJobs();

        $job->assertReleased(60);
        $this->assertStringContainsString('spojení selhalo', (string) $this->state()['last_error']);
    }

    public function test_errors_while_sending_and_failures_of_the_own_job_are_not_captured(): void
    {
        $klaxon = $this->app->make(Klaxon::class);

        // Během odesílání (úloha, klaxon:flush, šťouchnutí) se nic nezachytává.
        $klaxon->sending(true);
        Log::error('Chyba uvnitř odesílání');
        $klaxon->sending(false);

        // Worker hlásí, že vlastní úloha překročila pokusy nebo čas – to by jinak založilo další úlohu.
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

        // Přímo událostí – Monolog hostitelské aplikace by na takovém kontextu spadl sám, ještě před knihovnou.
        event(new MessageLogged('error', 'Kontext s potížemi', ['broken' => $broken, 'stream' => $resource, 'inf' => INF]));

        $context = $this->onlyEvent()['context'];
        $this->assertStringContainsString('@anonymous', $context['broken']);
        $this->assertSame('[resource stream]', $context['stream']);
        $this->assertSame('INF', $context['inf']);
        $this->assertSame([], $this->internalErrors);
    }
}
