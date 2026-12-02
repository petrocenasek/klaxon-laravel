<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Klaxon\Laravel\Queue\Outbox;
use Klaxon\Laravel\Tests\Concerns\InspectsOutbox;
use Klaxon\Laravel\Transport\Flusher;
use RuntimeException;

/**
 * Aplikace bez workeru (zadání 5.9, 7.4): klaxon:flush ze scheduleru nebo šťouchnutí zpracuje vlastní frontu
 * Klaxonu (KLAXON_QUEUE) – nikdy sdílenou frontu aplikace – a zálohu: s funkční frontou ji do ní vrátí, bez ní
 * pošle přímo. Výpadek serveru úlohu jen odloží. Běží vždy jen jeden flush naráz.
 */
class FlushTest extends TestCase
{
    use InspectsOutbox;

    protected bool $realQueue = true;

    /** @var list<array<string, mixed>> */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('klaxon.queue.name', 'klaxon');
    }

    private function serverAccepts(): void
    {
        Http::fake(function (Request $request) {
            $body = json_decode((string) gzdecode($request->body()), true);
            if (str_ends_with($request->url(), '/api/v1/events')) {
                $this->sent = [...$this->sent, ...$body['events']];
            }

            return Http::response(['accepted' => count($body['events'] ?? []), 'duplicates' => 0, 'rejected' => [], 'status' => 'ok'], 202);
        });
    }

    public function test_without_a_worker_the_flush_processes_the_klaxon_queue(): void
    {
        $this->serverAccepts();
        report(new RuntimeException('Zakázka nejde uložit'));
        $this->app->make(Outbox::class)->flush();
        $this->assertSame(1, DB::table('jobs')->where('queue', 'klaxon')->count());

        $result = $this->app->make(Flusher::class)->flush(5, 'schedule');

        $this->assertSame('ok', $result['status']);
        $this->assertSame(1, $result['processed']);
        $this->assertSame(['Zakázka nejde uložit'], array_column($this->sent, 'message'));
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertArrayHasKey('schedule', $this->state()['last_flush']);
    }

    public function test_the_shared_queue_of_the_application_is_never_processed_by_the_flush(): void
    {
        config()->set('klaxon.queue.name', null);
        $this->serverAccepts();
        report(new RuntimeException('Pro worker aplikace'));
        $this->app->make(Outbox::class)->flush();

        $result = $this->app->make(Flusher::class)->flush(5, 'schedule');

        $this->assertSame(0, $result['processed']);
        $this->assertSame(1, DB::table('jobs')->where('queue', 'default')->count(), 'Úlohu zpracuje worker aplikace.');
        $this->assertSame([], $this->sent);
    }

    public function test_a_server_outage_releases_the_job_for_later(): void
    {
        Http::fake(['*' => Http::response('Bad Gateway', 502)]);
        report(new RuntimeException('Zakázka nejde uložit'));
        $this->app->make(Outbox::class)->flush();

        $this->app->make(Flusher::class)->flush(5, 'schedule');

        $job = DB::table('jobs')->sole();
        $this->assertSame(1, (int) $job->attempts);
        $this->assertGreaterThanOrEqual(time() + 55, (int) $job->available_at, 'Další pokus za minutu.');
    }

    public function test_the_fallback_goes_back_into_a_working_queue_and_is_sent(): void
    {
        $this->serverAccepts();
        $this->storeFallback([$this->sampleEvent('ze-zalohy')]);

        $this->app->make(Flusher::class)->flush(5, 'schedule');

        $this->assertSame([], $this->fallbackEvents());
        $this->assertSame(['Chyba ze-zalohy'], array_column($this->sent, 'message'));
    }

    public function test_without_a_usable_queue_the_fallback_is_sent_directly_and_kept_on_failure(): void
    {
        config()->set('klaxon.queue.connection', 'sync');
        config()->set('queue.connections.sync', ['driver' => 'sync']);
        $this->storeFallback([$this->sampleEvent('a'), $this->sampleEvent('b')]);

        $up = false;
        Http::fake(function (Request $request) use (&$up) {
            if (! $up) {
                return Http::response('Bad Gateway', 502);
            }
            $body = json_decode((string) gzdecode($request->body()), true);

            return Http::response(['accepted' => count($body['events'] ?? []), 'duplicates' => 0, 'rejected' => [], 'status' => 'ok'], 202);
        });

        $result = $this->app->make(Flusher::class)->flush(5, 'schedule');
        $this->assertSame('backoff', $result['status']);
        $this->assertCount(2, $this->fallbackEvents(), 'Záloha zůstala na příště.');

        $this->setState(['next_attempt_at' => null, 'backoff_minutes' => 0]);
        $up = true;
        $result = $this->app->make(Flusher::class)->flush(5, 'schedule');

        $this->assertSame(2, $result['sent']);
        $this->assertSame([], $this->fallbackEvents());
    }

    public function test_only_one_flush_runs_at_a_time(): void
    {
        @mkdir($this->fallbackPath, 0775, true);
        $lock = fopen($this->fallbackPath.DIRECTORY_SEPARATOR.'flush.lock', 'c') ?: throw new RuntimeException('zámek');
        flock($lock, LOCK_EX);

        try {
            $this->assertSame('locked', $this->app->make(Flusher::class)->flush(5, 'schedule')['status']);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function test_a_heartbeat_is_sent_at_most_every_five_minutes_even_with_nothing_to_send(): void
    {
        $this->serverAccepts();

        $this->assertTrue($this->app->make(Flusher::class)->flush(5, 'schedule')['heartbeat']);
        $this->assertFalse($this->app->make(Flusher::class)->flush(5, 'schedule')['heartbeat']);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/v1/heartbeat')
            && json_decode((string) gzdecode($request->body()), true)['modes'] === ['queue', 'schedule']);
    }
}
