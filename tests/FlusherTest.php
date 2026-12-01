<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Klaxon\Laravel\Tests\Concerns\InspectsSpool;
use Klaxon\Laravel\Transport\Flusher;

/**
 * Odesílání fronty (zadání 7.4, protokol 2.6): jediný běh naráz, dávky po 100, gzip a Bearer klíč; podle odpovědi
 * smaže (202, 400), pozastaví na hodinu (401/403), rozdělí (413), počká (429) nebo opakuje s rostoucí prodlevou
 * (5xx, výpadek). Zaseknuté soubory vrátí, staré zahodí, heartbeat nejvýš jednou za 5 minut.
 */
class FlusherTest extends TestCase
{
    use InspectsSpool;

    /** @var list<array<string, mixed>> */
    private array $batches = [];

    public function test_accepted_events_are_sent_as_one_gzip_batch_and_deleted(): void
    {
        $this->spoolEvent('a');
        $this->spoolEvent('b');
        $this->fakeServer(['events' => fn () => Http::response(['accepted' => 2, 'duplicates' => 0, 'rejected' => []], 202)]);

        $result = $this->flush();

        $this->assertSame('ok', $result['status']);
        $this->assertSame(2, $result['sent']);
        $this->assertSame([], $this->spoolFiles());
        $this->assertSame([], $this->spoolFiles('sending'));

        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/api/v1/events')) {
                return false;
            }

            $body = json_decode((string) gzdecode($request->body()), true);

            return $request->hasHeader('Authorization', 'Bearer '.self::KEY)
                && $request->hasHeader('Content-Encoding', 'gzip')
                && $request->hasHeader('User-Agent', 'klaxon-laravel/0.1.0')
                && $body['sdk'] === ['name' => 'klaxon-laravel', 'version' => '0.1.0']
                && count($body['events']) === 2;
        });

        $state = $this->state();
        $this->assertNotNull($state['last_success_at']);
        $this->assertNull($state['last_error']);
        $this->assertSame(2, $state['sent_total']);
    }

    public function test_a_server_rejection_of_single_events_still_deletes_them(): void
    {
        $this->spoolEvent('a');
        $this->fakeServer(['events' => fn () => Http::response(['accepted' => 0, 'duplicates' => 0, 'rejected' => [['event_id' => 'x', 'reason' => 'invalid']]], 202)]);

        $this->flush();

        $this->assertSame([], $this->spoolFiles());
    }

    public function test_an_invalid_batch_is_dropped_and_not_retried(): void
    {
        $this->spoolEvent('a');
        $this->fakeServer(['events' => fn () => Http::response(['error' => 'Chybí pole events.'], 400)]);

        $result = $this->flush();

        $this->assertSame(1, $result['dropped']);
        $this->assertSame([], $this->spoolFiles());
        $this->assertSame(1, $this->state()['dropped_total']);
        $this->assertSame('HTTP 400: Chybí pole events.', $this->state()['last_error']);
    }

    public function test_an_unknown_or_revoked_key_pauses_sending_for_an_hour(): void
    {
        foreach ([401, 403] as $status) {
            $this->setState(['paused_until' => null]);
            $this->spoolEvent('a');
            $this->fakeServer(['events' => fn () => Http::response(['error' => 'Neplatný klíč.'], $status)]);

            $result = $this->flush();

            $this->assertSame('paused', $result['status']);
            $this->assertCount(1, $this->spoolFiles(), 'Události zůstaly ve frontě.');
            $this->assertEqualsWithDelta(time() + 3600, $this->state()['paused_until'], 5);

            // Během pozastavení se nic neposílá.
            $this->batches = [];
            $this->assertSame('paused', $this->flush()['status']);
            $this->assertSame([], $this->batches);
            unlink($this->spoolFiles()[0]);
        }
    }

    public function test_a_too_large_batch_is_split_in_halves_and_a_single_too_large_event_dropped(): void
    {
        foreach (['a', 'b', 'c', 'd'] as $name) {
            $this->spoolEvent($name, ['message' => 'Chyba '.$name]);
        }

        // Server unese nejvýš dvě události v dávce a událost „c“ je sama o sobě moc velká.
        $this->fakeServer(['events' => function (Request $request) {
            $events = json_decode((string) gzdecode($request->body()), true)['events'];
            $messages = array_column($events, 'message');

            return count($events) > 2 || in_array('Chyba c', $messages, true)
                ? Http::response(['error' => 'Příliš velké.'], 413)
                : Http::response(['accepted' => count($events), 'duplicates' => 0, 'rejected' => []], 202);
        }]);

        $result = $this->flush();

        $this->assertSame('ok', $result['status']);
        $this->assertSame(3, $result['sent']);
        $this->assertSame(1, $result['dropped']);
        $this->assertSame([], $this->spoolFiles());
        $this->assertSame(1, $this->state()['dropped_total']);
    }

    public function test_a_rate_limit_waits_as_long_as_retry_after_says(): void
    {
        $this->spoolEvent('a');
        $this->fakeServer(['events' => fn () => Http::response('', 429, ['Retry-After' => '120'])]);

        $result = $this->flush();

        $this->assertSame('backoff', $result['status']);
        $this->assertCount(1, $this->spoolFiles());
        $this->assertEqualsWithDelta(time() + 120, $this->state()['next_attempt_at'], 5);
    }

    public function test_an_outage_is_retried_after_one_two_four_minutes_up_to_an_hour(): void
    {
        $this->spoolEvent('a');
        $this->fakeServer(['events' => fn () => Http::response('Bad Gateway', 502)]);

        foreach ([1, 2, 4, 8, 16, 32, 60, 60] as $minutes) {
            $this->setState(['next_attempt_at' => null]);

            $this->assertSame('backoff', $this->flush()['status']);
            $this->assertSame($minutes, $this->state()['backoff_minutes']);
            $this->assertEqualsWithDelta(time() + $minutes * 60, $this->state()['next_attempt_at'], 5);
        }

        $this->assertCount(1, $this->spoolFiles());
        $this->assertSame('HTTP 502: Bad Gateway', $this->state()['last_error']);

        // Během prodlevy se neposílá vůbec.
        $this->batches = [];
        $this->assertSame('backoff', $this->flush()['status']);
        $this->assertSame([], $this->batches);
    }

    public function test_a_connection_failure_counts_as_an_outage_and_success_resets_the_delay(): void
    {
        $this->spoolEvent('a');
        $down = true;
        $this->fakeServer(['events' => function () use (&$down) {
            return $down
                ? throw new ConnectionException('cURL error 7: Connection refused')
                : Http::response(['accepted' => 1, 'duplicates' => 0, 'rejected' => []], 202);
        }]);

        $this->assertSame('backoff', $this->flush()['status']);
        $this->assertStringContainsString('spojení selhalo', (string) $this->state()['last_error']);

        $this->setState(['next_attempt_at' => null]);
        $down = false;

        $this->assertSame('ok', $this->flush()['status']);
        $this->assertSame(0, $this->state()['backoff_minutes']);
        $this->assertNull($this->state()['last_error']);
    }

    public function test_only_one_flush_runs_at_a_time(): void
    {
        $this->spoolEvent('a');
        $this->fakeServer();
        @mkdir($this->spoolPath, 0775, true);
        $lock = fopen($this->spoolPath.'/flush.lock', 'c');
        flock($lock, LOCK_EX);

        $result = $this->flush();

        flock($lock, LOCK_UN);
        fclose($lock);
        $this->assertSame('locked', $result['status']);
        $this->assertSame([], $this->batches);
        $this->assertCount(1, $this->spoolFiles());
    }

    public function test_batches_hold_at_most_one_hundred_events(): void
    {
        foreach (range(1, 250) as $i) {
            $this->spoolEvent('e'.$i);
        }
        $this->fakeServer();

        $result = $this->flush();

        $this->assertSame(250, $result['sent']);
        $this->assertSame([100, 100, 50], array_map('count', array_column($this->batches, 'events')));
    }

    public function test_files_stuck_in_sending_for_over_ten_minutes_go_back_to_the_queue(): void
    {
        $stuck = $this->spoolEvent('stuck', [], 'sending');
        $fresh = $this->spoolEvent('fresh', [], 'sending');
        touch($stuck, time() - 11 * 60);
        $this->fakeServer();

        $result = $this->flush();

        $this->assertSame(1, $result['sent']);
        $this->assertSame(['Chyba stuck'], array_column(array_merge(...array_column($this->batches, 'events')), 'message'));
        $this->assertFileExists($fresh, 'Čerstvý soubor v sending/ patří běžícímu odesílání.');
    }

    public function test_events_older_than_seven_days_are_dropped(): void
    {
        $this->spoolEvent('old', ['occurred_at' => gmdate('Y-m-d\TH:i:s', time() - 8 * 86400).'.000Z']);
        $this->spoolEvent('new');
        $this->fakeServer();

        $result = $this->flush();

        $this->assertSame(1, $result['sent']);
        $this->assertSame(1, $result['dropped']);
        $this->assertSame(1, $this->state()['dropped_total']);
    }

    public function test_a_heartbeat_is_sent_at_most_every_five_minutes_even_with_an_empty_queue(): void
    {
        $this->fakeServer();

        $this->assertTrue($this->flush()['heartbeat']);
        $this->assertFalse($this->flush()['heartbeat']);

        $this->setState(['last_heartbeat_at' => time() - 301]);
        $this->assertTrue($this->flush()['heartbeat']);

        $heartbeat = $this->heartbeats[0];
        $this->assertSame(['name' => 'klaxon-laravel', 'version' => '0.1.0'], $heartbeat['sdk']);
        $this->assertSame('1.0.28', $heartbeat['release']);
        $this->assertSame('production', $heartbeat['environment']);
        $this->assertSame(0, $heartbeat['queue']['pending']);
        $this->assertSame(['schedule', 'lottery'], $heartbeat['modes']);
        $this->assertArrayHasKey('schedule', $heartbeat['triggers']);
    }

    public function test_the_heartbeat_reports_dropped_events_and_the_last_error(): void
    {
        $this->setState(['dropped_total' => 7, 'last_error' => 'HTTP 502: Bad Gateway']);
        $this->spoolEvent('a');
        $this->fakeServer(['events' => fn () => Http::response(['error' => 'Chybí pole events.'], 400)]);

        $this->flush();

        $this->assertSame(8, $this->heartbeats[0]['queue']['dropped_total']);
        $this->assertSame('HTTP 400: Chybí pole events.', $this->heartbeats[0]['queue']['last_error']);
    }

    public function test_nothing_is_sent_without_a_key(): void
    {
        config()->set('klaxon.key', '');
        $this->spoolEvent('a');
        $this->fakeServer();

        $this->assertSame('disabled', $this->flush()['status']);
        Http::assertNothingSent();
    }

    /** @var list<array<string, mixed>> */
    private array $heartbeats = [];

    /** @return array{status: string, sent: int, failed: int, dropped: int, heartbeat: bool} */
    private function flush(): array
    {
        return $this->app->make(Flusher::class)->flush(10, 'schedule');
    }

    /** @param  array<string, callable>  $responses  'events' / 'heartbeat' => fn (Request) */
    private function fakeServer(array $responses = []): void
    {
        Http::fake(function (Request $request) use ($responses) {
            $body = json_decode((string) gzdecode($request->body()), true);

            if (str_ends_with($request->url(), '/api/v1/heartbeat')) {
                $this->heartbeats[] = $body;

                return isset($responses['heartbeat']) ? $responses['heartbeat']($request) : Http::response(['status' => 'ok'], 200);
            }

            $this->batches[] = $body;

            return isset($responses['events'])
                ? $responses['events']($request)
                : Http::response(['accepted' => count($body['events']), 'duplicates' => 0, 'rejected' => []], 202);
        });
    }
}
