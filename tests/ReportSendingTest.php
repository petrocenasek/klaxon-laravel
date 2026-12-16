<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Klaxon\Laravel\Queue\Outbox;
use Klaxon\Laravel\Queue\SendEvents;
use Klaxon\Laravel\Report\ReportSender;
use Klaxon\Laravel\Support\StateStore;
use Klaxon\Laravel\Tests\Concerns\BuildsReports;
use Klaxon\Laravel\Tests\Concerns\InspectsOutbox;
use Klaxon\Laravel\Transport\Flusher;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * When the status report goes out (ZADANI-STAV 3.1-3.3, protocol 7.3): only from Flusher::flush() - the scheduler
 * and the poke, after the queue - once per interval (KLAXON_REPORT_INTERVAL, else the server's, else 60 minutes),
 * with the attempt written before sending; every answer of table 7.3; never during a pause, a backoff, with too
 * little time left, with an unwritable state, from SendEvents or when switched off.
 */
class ReportSendingTest extends TestCase
{
    use BuildsReports;
    use InspectsOutbox;

    private const POKE_SECRET = 'poke-tajemstvi-pro-testy';

    protected bool $realQueue = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableReport();
        config()->set('klaxon.queue.name', 'klaxon');
    }

    public function test_the_scheduler_flush_sends_a_due_report_after_the_queue(): void
    {
        $this->fakeReportServer();
        report(new RuntimeException('Zakázka nejde uložit'));
        $this->app->make(Outbox::class)->flush();

        $result = $this->app->make(Flusher::class)->flush(30, 'schedule');

        $this->assertTrue($result['report']);
        $this->assertSame(
            ['/api/v1/events', '/api/v1/heartbeat', '/api/v1/report'],
            Http::recorded()->map(fn (array $pair) => parse_url($pair[0]->url(), PHP_URL_PATH))->all(),
            'Queue first, then the heartbeat, the report last.',
        );
        $this->assertSame('production', $this->sentReports()[0]['environment']);
        $this->assertIsInt($this->state()['report_last_success_at']);
        $this->assertNull($this->state()['report_retry_at']);
    }

    public function test_klaxon_flush_says_that_it_sent_the_report(): void
    {
        $this->fakeReportServer();

        $this->artisan('klaxon:flush')->expectsOutputToContain('status report sent')->assertSuccessful();
    }

    #[DefineEnvironment('withPokeSecret')]
    public function test_a_poke_sends_a_due_report_too_though_it_sends_no_heartbeat(): void
    {
        $this->fakeReportServer();

        $this->poke()->assertOk()->assertJsonPath('flushed.status', 'ok');

        $this->assertCount(1, $this->sentReports());
        Http::assertNotSent(fn (Request $request) => str_ends_with($request->url(), '/api/v1/heartbeat'));
    }

    #[DefineEnvironment('withPokeSecret')]
    public function test_when_cron_handles_the_queue_a_poke_leaves_the_report_to_cron(): void
    {
        $this->fakeReportServer();
        $this->setState(['last_flush' => ['schedule' => gmdate('Y-m-d\TH:i:s.000\Z', time() - 60)]]);

        $this->poke()->assertOk()->assertJsonPath('flushed.status', 'skipped');

        Http::assertNothingSent();
    }

    #[DefineEnvironment('withPokeSecret')]
    public function test_a_poke_with_a_database_that_does_not_answer_fits_into_the_server_timeout(): void
    {
        if (! extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('Needs pdo_mysql.');
        }

        // A "database" that accepts the connection (the kernel does) but never says a word - a hung server.
        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error) ?: throw new RuntimeException($error);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
        config()->set('database.connections.hung', [
            'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => $port, 'database' => 'shop', 'username' => 'shop', 'password' => 'x',
        ]);
        config()->set('database.default', 'hung');
        config()->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'hung', 'table' => 'failed_jobs']);
        $this->fakeReportServer();

        $started = microtime(true);
        $response = $this->poke();
        $seconds = microtime(true) - $started;
        fclose($server);

        $response->assertOk();
        $this->assertLessThan(6, $seconds, 'The server gives a poke 10 s; one probe of a hung database takes about 2 s.');
        $report = $this->sentReports()[0];
        $this->assertSame(['status' => 'fail'], $report['checks']['database']);
        $this->assertSame(['status' => 'unknown'], $report['checks']['failed_jobs'], 'The same database is not waited for twice.');
    }

    public function test_the_report_goes_out_once_per_interval(): void
    {
        $this->fakeReportServer();
        $flusher = $this->app->make(Flusher::class);

        $this->assertTrue($flusher->flush(30, 'schedule')['report']);
        $this->assertFalse($flusher->flush(30, 'schedule')['report'], 'A minute later it is not due.');

        $this->setState(['report_last_success_at' => time() - 59 * 60]);
        $this->assertFalse($flusher->flush(30, 'schedule')['report']);

        $this->setState(['report_last_success_at' => time() - 60 * 60]);
        $this->assertTrue($flusher->flush(30, 'schedule')['report'], 'After 60 minutes it is due again.');

        $this->assertCount(2, $this->sentReports());
    }

    public function test_the_interval_from_the_servers_answer_is_used_when_the_application_sets_none(): void
    {
        $this->fakeReportServer(200, ['status' => 'ok', 'server_time' => 'x', 'interval_minutes' => 15]);
        $sender = $this->app->make(ReportSender::class);

        $this->assertSame(60, $sender->interval(), 'Before the first answer: 60 minutes.');
        $this->assertTrue($sender->sendIfDue(microtime(true) + 30));

        $this->assertSame(15, $this->state()['report_server_interval']);
        $this->assertSame(15, $sender->interval());
        $this->assertSame('server', $sender->intervalSource());
        $this->assertSame($this->state()['report_last_success_at'] + 15 * 60, $sender->nextAt());
        $this->assertSame(15, $this->buildReport()['interval_minutes']);
    }

    public function test_the_applications_interval_wins_over_the_servers(): void
    {
        config()->set('klaxon.report.interval', '30');
        $this->setState(['report_server_interval' => 15]);
        $sender = $this->app->make(ReportSender::class);

        $this->assertSame(30, $sender->interval());
        $this->assertSame('application', $sender->intervalSource());
        $this->assertSame(30, $this->buildReport()['interval_minutes']);
    }

    /** @return array<string, array{mixed, int}> */
    public static function applicationIntervals(): array
    {
        return [
            'below the minimum' => ['1', 5],
            'the minimum' => ['5', 5],
            'a number' => [120, 120],
            'with spaces' => [' 45 ', 45],
            'the maximum' => ['10080', 10080],
            'above the maximum' => ['20000', 10080],
            'absurdly large' => ['1e30', 10080],
            'negative' => ['-30', 5],
            'empty = not set' => ['', 60],
            'null = not set' => [null, 60],
            'not a number = not set' => ['hourly', 60],
        ];
    }

    #[DataProvider('applicationIntervals')]
    public function test_the_applications_interval_is_kept_within_5_and_10080_minutes(mixed $configured, int $expected): void
    {
        config()->set('klaxon.report.interval', $configured);

        $this->assertSame($expected, $this->app->make(ReportSender::class)->interval());
    }

    /** @return array<string, array{mixed}> */
    public static function invalidServerIntervals(): array
    {
        return [
            'below 5' => [4],
            'above 10080' => [10081],
            'zero' => [0],
            'negative' => [-15],
            'a string' => ['15'],
            'a fraction' => [15.5],
            'null' => [null],
        ];
    }

    #[DataProvider('invalidServerIntervals')]
    public function test_a_server_interval_outside_the_bounds_is_ignored(mixed $interval): void
    {
        $this->setState(['report_server_interval' => 30]);
        $this->fakeReportServer(200, ['status' => 'ok', 'interval_minutes' => $interval]);
        $sender = $this->app->make(ReportSender::class);

        $this->assertTrue($sender->sendIfDue(microtime(true) + 30));

        $this->assertSame(30, $this->state()['report_server_interval'], 'The last valid interval stays.');
        $this->assertSame(30, $sender->interval());
    }

    /** @return array<string, array{int, array<string, string>, int|null, bool}> status, headers, retry in s, paused */
    public static function answers(): array
    {
        return [
            '200 accepted' => [200, [], null, false],
            '400 unreadable' => [400, [], 3600, false],
            '413 too large' => [413, [], 3600, false],
            '422 missing fields' => [422, [], 3600, false],
            '401 invalid key' => [401, [], 600, true],
            '403 revoked key' => [403, [], 600, true],
            '404 older server' => [404, [], 3600, false],
            '429 with Retry-After' => [429, ['Retry-After' => '120'], 120, false],
            '429 without Retry-After' => [429, [], 600, false],
            '500 outage' => [500, [], 600, false],
            '503 outage' => [503, [], 600, false],
        ];
    }

    /** @param  array<string, string>  $headers */
    #[DataProvider('answers')]
    public function test_every_answer_of_protocol_7_3_sets_the_next_attempt(int $status, array $headers, ?int $retry, bool $paused): void
    {
        $this->fakeReportServer($status, $status === 200 ? null : ['error' => 'Nope.'], $headers);
        $sender = $this->app->make(ReportSender::class);
        $now = time();

        $this->assertSame($status === 200, $sender->sendIfDue(microtime(true) + 30));

        $state = $this->state();
        if ($retry === null) {
            $this->assertNull($state['report_retry_at']);
            $this->assertGreaterThanOrEqual($now, $state['report_last_success_at']);
            $this->assertNull($state['report_last_error']);
        } else {
            $this->assertEqualsWithDelta($now + $retry, $state['report_retry_at'], 3);
            $this->assertNull($state['report_last_success_at']);
            $this->assertStringStartsWith('HTTP '.$status, (string) $state['report_last_error']);
        }

        if ($paused) {
            $this->assertEqualsWithDelta($now + 3600, $state['paused_until'], 3, 'Sending is paused for an hour, as with the heartbeat.');
            $this->assertStringStartsWith('HTTP '.$status, (string) $state['last_error']);
        } else {
            $this->assertNull($state['paused_until']);
        }

        // Nothing more goes out before the next attempt is due.
        $this->assertFalse($sender->sendIfDue(microtime(true) + 30));
        $this->assertCount(1, $this->sentReports());
    }

    public function test_a_connection_error_retries_in_ten_minutes(): void
    {
        Http::preventStrayRequests();
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
        $now = time();

        $this->assertFalse($this->app->make(ReportSender::class)->sendIfDue(microtime(true) + 30));

        $this->assertEqualsWithDelta($now + 600, $this->state()['report_retry_at'], 3);
        $this->assertStringContainsString('connection failed', (string) $this->state()['report_last_error']);
    }

    public function test_after_a_failure_the_interval_counts_from_the_next_success(): void
    {
        $this->fakeReportServer();
        $this->setState(['report_retry_at' => time() - 1, 'report_last_success_at' => time() - 5 * 3600]);

        $this->assertTrue($this->app->make(ReportSender::class)->sendIfDue(microtime(true) + 30));
        $this->assertFalse($this->app->make(ReportSender::class)->due());
    }

    public function test_an_unwritable_state_means_no_report(): void
    {
        // state.json "inside" a regular file - it can be written on no system. Every minute would send otherwise.
        $blocker = dirname($this->fallbackPath).DIRECTORY_SEPARATOR.'soubor';
        @mkdir(dirname($blocker), 0775, true);
        file_put_contents($blocker, 'x');
        $this->app->instance(StateStore::class, new StateStore($blocker.DIRECTORY_SEPARATOR.'state.json'));
        $this->fakeReportServer();

        $this->assertFalse($this->app->make(Flusher::class)->flush(30, 'schedule')['report']);
        $this->assertFalse($this->app->make(ReportSender::class)->sendIfDue(microtime(true) + 30));

        $this->assertSame([], $this->sentReports());
    }

    /** @return array<string, array{string}> */
    public static function holds(): array
    {
        return [
            'paused after 401/403' => ['paused_until'],
            'backoff after an outage' => ['next_attempt_at'],
        ];
    }

    #[DataProvider('holds')]
    public function test_nothing_is_sent_during_a_pause_or_a_backoff(string $key): void
    {
        $this->fakeReportServer();
        $this->setState([$key => time() + 600]);

        $this->assertFalse($this->app->make(Flusher::class)->flush(30, 'schedule')['report']);

        $this->assertSame([], $this->sentReports());
    }

    public function test_nothing_is_sent_with_less_than_two_seconds_left(): void
    {
        $this->fakeReportServer();

        $this->assertFalse($this->app->make(ReportSender::class)->sendIfDue(microtime(true) + 1.9));
        $this->assertFalse($this->app->make(Flusher::class)->flush(1, 'schedule')['report']);

        $this->assertSame([], $this->sentReports());
        $this->assertNull($this->state()['report_last_attempt_at'], 'Not even an attempt is recorded - it waits for the next run.');
    }

    public function test_a_disabled_report_is_never_sent(): void
    {
        config()->set('klaxon.report.enabled', false);
        $this->fakeReportServer();

        $this->assertFalse($this->app->make(Flusher::class)->flush(30, 'schedule')['report']);

        $this->assertSame([], $this->sentReports());
    }

    public function test_the_send_events_job_never_sends_the_report(): void
    {
        $this->fakeReportServer();
        $job = (new SendEvents([$this->sampleEvent('a')]))->withFakeQueueInteractions();

        $this->app->call([$job, 'handle']);

        Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/api/v1/events'));
        $this->assertSame([], $this->sentReports());
    }

    /** @param  \Illuminate\Foundation\Application  $app */
    protected function withPokeSecret($app): void
    {
        $app['config']->set('klaxon.poke_secret', self::POKE_SECRET);
    }

    private function poke(): TestResponse
    {
        $timestamp = time();
        $body = '{"project":"vnt"}';

        return $this->call('POST', '/_klaxon/flush', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_KLAXON_TIMESTAMP' => (string) $timestamp,
            'HTTP_X_KLAXON_SIGNATURE' => 'sha256='.hash_hmac('sha256', $timestamp.'.'.$body, self::POKE_SECRET),
        ], $body);
    }
}
