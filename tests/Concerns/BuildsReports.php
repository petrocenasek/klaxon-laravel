<?php

namespace Klaxon\Laravel\Tests\Concerns;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Klaxon\Laravel\Report\Packages\ComposerPackages;
use Klaxon\Laravel\Report\ReportSender;

/**
 * Status report in tests (ZADANI-STAV 3): switches it on, builds it as klaxon:report --dry-run would, fakes the server
 * (never a real request) and gives access to the fixture application in Fixtures/report/app.
 */
trait BuildsReports
{
    protected function enableReport(): void
    {
        config()->set('klaxon.report.enabled', true);
    }

    /** @return array<string, mixed> the report as it would be sent now */
    protected function buildReport(float $seconds = 30): array
    {
        return $this->app->make(ReportSender::class)->payload(microtime(true) + $seconds);
    }

    /**
     * The server answers /api/v1/report with $status (and accepts everything else); no request leaves the test.
     *
     * @param  array<string, mixed>|null  $body  null = 200 with an interval of 60
     * @param  array<string, string>  $headers
     */
    protected function fakeReportServer(int $status = 200, ?array $body = null, array $headers = []): void
    {
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($status, $body, $headers) {
            if (str_ends_with($request->url(), '/api/v1/report')) {
                return Http::response($body ?? ['status' => 'ok', 'server_time' => gmdate('Y-m-d\TH:i:s.000\Z'), 'interval_minutes' => 60], $status, $headers);
            }

            return Http::response(['accepted' => 0, 'duplicates' => 0, 'rejected' => [], 'status' => 'ok'], 202);
        });
    }

    /** @return list<array<string, mixed>> report bodies sent to the (fake) server */
    protected function sentReports(): array
    {
        return Http::recorded(fn (Request $request) => str_ends_with($request->url(), '/api/v1/report'))
            ->map(fn (array $pair) => json_decode((string) gzdecode($pair[0]->body()), true))
            ->values()
            ->all();
    }

    /** @return list<string> raw (decompressed) bodies of every request sent */
    protected function sentBodies(): array
    {
        return Http::recorded()->map(fn (array $pair) => (string) gzdecode($pair[0]->body()))->values()->all();
    }

    protected function fixtureApp(string $path = ''): string
    {
        return dirname(__DIR__).DIRECTORY_SEPARATOR.'Fixtures'.DIRECTORY_SEPARATOR.'report'.DIRECTORY_SEPARATOR.'app'
            .($path === '' ? '' : DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path));
    }

    /** Composer packages come from the fixture application instead of this repository's vendor/. */
    protected function useFixtureApp(): void
    {
        $this->app->bind(ComposerPackages::class, fn () => new ComposerPackages($this->fixtureApp('vendor/composer'), $this->fixtureApp()));
        config()->set('klaxon.report.npm_lock', $this->fixtureApp('package-lock.json'));
    }

    /**
     * A filesystem root with the given files (e.g. "proc/meminfo"), as the system collectors read it on Linux.
     *
     * @param  array<string, string>  $files
     */
    protected function systemRoot(array $files): string
    {
        $root = dirname($this->fallbackPath).DIRECTORY_SEPARATOR.'root-'.bin2hex(random_bytes(4));

        foreach ($files as $path => $content) {
            $file = $root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
            @mkdir(dirname($file), 0775, true);
            file_put_contents($file, $content);
        }

        @mkdir($root, 0775, true);

        return $root;
    }

    protected function createFailedJobsTable(): void
    {
        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });

        config()->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'testing', 'table' => 'failed_jobs']);
    }
}
