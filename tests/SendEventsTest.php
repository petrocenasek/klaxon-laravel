<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Klaxon\Laravel\Queue\SendEvents;
use Klaxon\Laravel\Tests\Concerns\InspectsOutbox;

/**
 * SendEvents job (spec 7.4, protocol 2.6): sends the batch as gzip and, based on the server response, finishes, drops
 * or is released - 401/403 for an hour, 429 per Retry-After, outage 1, 2, 4 ... 60 min. Splits a batch that is too
 * large, drops old events, after a success moves the fallback back to the queue and sends a heartbeat at most every
 * 5 minutes.
 */
class SendEventsTest extends TestCase
{
    use InspectsOutbox;

    private function job(array $events): SendEvents
    {
        $job = new SendEvents($events);
        $job->withFakeQueueInteractions();
        $this->app->call([$job, 'handle']);

        return $job;
    }

    public function test_accepted_events_are_sent_as_one_gzip_batch_and_the_job_ends(): void
    {
        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $sent[] = ['url' => $request->url(), 'headers' => $request->headers(), 'body' => json_decode((string) gzdecode($request->body()), true)];

            return Http::response(['accepted' => 2, 'duplicates' => 0, 'rejected' => []], 202);
        });

        $job = $this->job([$this->sampleEvent('a'), $this->sampleEvent('b')]);

        $job->assertNotReleased();
        $this->assertSame('https://klaxon.test/api/v1/events', $sent[0]['url']);
        $this->assertSame(['gzip'], $sent[0]['headers']['Content-Encoding']);
        $this->assertSame(['Bearer '.self::KEY], $sent[0]['headers']['Authorization']);
        $this->assertSame('klaxon-laravel', $sent[0]['body']['sdk']['name']);
        $this->assertSame(['Chyba a', 'Chyba b'], array_column($sent[0]['body']['events'], 'message'));
        $this->assertSame(2, $this->state()['sent_total']);
        $this->assertNotNull($this->state()['last_success_at']);
    }

    public function test_an_invalid_batch_is_dropped_and_not_retried(): void
    {
        Http::fake(['*/api/v1/events' => Http::response(['error' => 'The batch must have an events array and an sdk object.'], 400)]);

        $this->job([$this->sampleEvent('a')])->assertNotReleased();

        $this->assertSame(1, $this->state()['dropped_total']);
        $this->assertSame('HTTP 400: The batch must have an events array and an sdk object.', $this->state()['last_error']);
    }

    public function test_an_unknown_or_revoked_key_pauses_sending_for_an_hour(): void
    {
        Http::fake(['*' => Http::response(['error' => 'The key has been revoked.'], 403)]);

        $this->job([$this->sampleEvent('a')])->assertReleased(3600);
        $this->assertGreaterThan(time() + 3500, $this->state()['paused_until']);

        // Another job during the pause does not even call the server.
        Http::fake();
        $this->job([$this->sampleEvent('b')])->assertReleased();
        Http::assertNothingSent();
    }

    public function test_a_too_large_batch_is_split_in_halves_and_a_single_too_large_event_dropped(): void
    {
        $batches = [];
        Http::fake(function (Request $request) use (&$batches) {
            $events = json_decode((string) gzdecode($request->body()), true)['events'];
            $batches[] = array_column($events, 'message');

            return count($events) > 1 || $events[0]['message'] === 'Chyba obr'
                ? Http::response(['error' => 'The body is larger than 5 MB.'], 413)
                : Http::response(['accepted' => 1, 'duplicates' => 0, 'rejected' => []], 202);
        });

        $this->job([$this->sampleEvent('a'), $this->sampleEvent('obr')])->assertNotReleased();

        $this->assertSame([['Chyba a', 'Chyba obr'], ['Chyba a'], ['Chyba obr']], $batches);
        $this->assertSame(1, $this->state()['sent_total']);
        $this->assertSame(1, $this->state()['dropped_total']);
    }

    public function test_a_rate_limit_waits_as_long_as_retry_after_says(): void
    {
        Http::fake(['*' => Http::response(['error' => 'Limit.'], 429, ['Retry-After' => '42'])]);

        $this->job([$this->sampleEvent('a')])->assertReleased(42);
    }

    public function test_an_outage_is_retried_after_one_two_four_minutes_and_success_resets_the_delay(): void
    {
        $server = 'down';
        Http::fake(function () use (&$server) {
            return match ($server) {
                'down' => Http::response('Bad Gateway', 502),
                'refused' => throw new ConnectionException('Connection refused'),
                default => Http::response(['accepted' => 1, 'duplicates' => 0, 'rejected' => [], 'status' => 'ok'], 202),
            };
        });

        foreach ([60, 120, 240] as $delay) {
            $this->setState(['next_attempt_at' => null]);
            $this->job([$this->sampleEvent('a')])->assertReleased($delay);
        }

        $server = 'refused';
        $this->setState(['next_attempt_at' => null]);
        $this->job([$this->sampleEvent('a')])->assertReleased(480);

        $server = 'up';
        $this->setState(['next_attempt_at' => null]);
        $this->job([$this->sampleEvent('a')])->assertNotReleased();
        $this->assertSame(0, $this->state()['backoff_minutes']);
        $this->assertNull($this->state()['last_error']);
    }

    public function test_events_older_than_seven_days_are_dropped_without_sending(): void
    {
        Http::fake();

        $this->job([$this->sampleEvent('stara', ['occurred_at' => gmdate('Y-m-d\TH:i:s', time() - 8 * 86400).'.000Z'])])->assertNotReleased();

        Http::assertNothingSent();
        $this->assertSame(1, $this->state()['dropped_total']);
    }

    public function test_after_a_success_the_fallback_goes_back_into_the_queue(): void
    {
        $this->storeFallback([$this->sampleEvent('ze-zalohy')]);
        Http::fake(['*' => Http::response(['accepted' => 1, 'duplicates' => 0, 'rejected' => []], 202)]);

        $this->job([$this->sampleEvent('a')]);

        $this->assertSame([], $this->fallbackEvents());
        Queue::assertPushed(SendEvents::class, fn (SendEvents $job) => array_column($job->events, 'message') === ['Chyba ze-zalohy']);
    }

    public function test_a_heartbeat_goes_with_a_job_at_most_every_five_minutes(): void
    {
        $paths = [];
        Http::fake(function (Request $request) use (&$paths) {
            $paths[] = parse_url($request->url(), PHP_URL_PATH);

            return Http::response(['accepted' => 1, 'duplicates' => 0, 'rejected' => [], 'status' => 'ok'], 202);
        });

        $this->setState(['dropped_total' => 3]);
        $this->job([$this->sampleEvent('a')]);
        $this->job([$this->sampleEvent('b')]);

        $this->assertSame(['/api/v1/events', '/api/v1/heartbeat', '/api/v1/events'], $paths);
        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/heartbeat')
            && json_decode((string) gzdecode($request->body()), true)['queue']['dropped_total'] === 3);
    }

    public function test_nothing_is_sent_without_a_key(): void
    {
        config()->set('klaxon.key', null);
        Http::fake();

        $this->job([$this->sampleEvent('a')])->assertNotReleased();

        Http::assertNothingSent();
    }
}
