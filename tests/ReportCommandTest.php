<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Tests\Concerns\BuildsReports;
use Klaxon\Laravel\Tests\Concerns\InspectsOutbox;

/**
 * Report commands (ZADANI-STAV 3 "Příkazy"): klaxon:report sends now regardless of the interval and prints the
 * answer, --dry-run only prints the JSON and sends nothing; klaxon:status shows switch, interval, last and next report.
 */
class ReportCommandTest extends TestCase
{
    use BuildsReports;
    use InspectsOutbox;

    protected bool $realQueue = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableReport();
    }

    public function test_klaxon_report_sends_now_even_when_not_due_and_prints_the_answer(): void
    {
        $this->fakeReportServer(200, ['status' => 'ok', 'server_time' => '2026-12-16T10:00:00.000Z', 'interval_minutes' => 120]);
        $this->setState(['report_last_success_at' => time()]);

        $this->artisan('klaxon:report')
            ->expectsOutputToContain('Sending the status report to https://klaxon.test')
            ->expectsOutputToContain('Response: HTTP 200')
            ->expectsOutputToContain('"interval_minutes":120')
            ->expectsOutputToContain('next report goes out in 120 minutes')
            ->assertSuccessful();

        $this->assertCount(1, $this->sentReports());
        $this->assertSame(120, $this->state()['report_server_interval']);
    }

    public function test_klaxon_report_dry_run_prints_the_json_and_sends_nothing(): void
    {
        Http::preventStrayRequests();
        Http::fake();
        $before = $this->state();

        $status = Artisan::call('klaxon:report', ['--dry-run' => true]);
        $report = json_decode(Artisan::output(), true);

        $this->assertSame(0, $status);
        $this->assertIsArray($report, 'stdout is the JSON alone.');
        $this->assertSame(['name' => 'klaxon-laravel', 'version' => Klaxon::VERSION], $report['sdk']);
        $this->assertArrayHasKey('checks', $report);
        Http::assertNothingSent();
        $this->assertSame($before, $this->state(), 'A dry run changes no state.');
    }

    public function test_klaxon_report_dry_run_works_without_a_key_or_with_the_report_off(): void
    {
        config()->set('klaxon.key', null);
        config()->set('klaxon.report.enabled', false);
        Http::preventStrayRequests();
        Http::fake();

        $this->artisan('klaxon:report', ['--dry-run' => true])
            ->expectsOutputToContain('"reported_at"')
            ->expectsOutputToContain('is disabled')
            ->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_klaxon_report_refuses_when_the_report_is_off_or_klaxon_is_not_configured(): void
    {
        Http::preventStrayRequests();
        Http::fake();

        config()->set('klaxon.report.enabled', false);
        $this->artisan('klaxon:report')->expectsOutputToContain('KLAXON_REPORT=false')->assertFailed();

        config()->set('klaxon.report.enabled', true);
        config()->set('klaxon.key', null);
        $this->artisan('klaxon:report')->expectsOutputToContain('KLAXON_URL or KLAXON_KEY is missing')->assertFailed();

        Http::assertNothingSent();
    }

    public function test_klaxon_report_explains_an_older_server_and_an_unreachable_one(): void
    {
        $this->fakeReportServer(404, ['error' => 'Not found.']);
        $this->artisan('klaxon:report')->expectsOutputToContain('does not accept status reports yet')->assertFailed();

        Http::fake(fn () => throw new ConnectionException('Connection refused'));
        $this->artisan('klaxon:report')->expectsOutputToContain('Server unreachable')->assertFailed();
    }

    public function test_klaxon_status_shows_the_report_interval_and_its_source(): void
    {
        $last = time() - 600;
        $this->setState(['report_last_success_at' => $last, 'report_server_interval' => 15]);

        $this->artisan('klaxon:status')
            ->expectsOutputToContain('Status report')
            ->expectsOutputToContain('15 min (project settings in Klaxon)')
            ->expectsOutputToContain(gmdate('Y-m-d\TH:i:s', $last).'.000Z')
            ->expectsOutputToContain(gmdate('Y-m-d\TH:i:s', $last + 15 * 60).'.000Z')
            ->assertSuccessful();

        config()->set('klaxon.report.interval', 30);
        $this->artisan('klaxon:status')->expectsOutputToContain('30 min (KLAXON_REPORT_INTERVAL)')->assertSuccessful();
    }

    public function test_klaxon_status_says_when_nothing_would_send_the_report(): void
    {
        config()->set('klaxon.schedule', false);

        $this->artisan('klaxon:status')
            ->expectsOutputToContain('never - it goes out only with klaxon:flush')
            ->expectsOutputToContain('60 min (default)')
            ->assertSuccessful();
    }
}
