<?php

namespace Klaxon\Laravel\Tests;

use ErrorException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Klaxon\Laravel\Capture\Breadcrumbs;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Queue\Outbox;
use Klaxon\Laravel\Report\Backends;
use Klaxon\Laravel\Report\Checks\DatabaseCheck;
use Klaxon\Laravel\Report\Collector;
use Klaxon\Laravel\Report\Collectors\OsCollector;
use Klaxon\Laravel\Report\Collectors\RuntimeCollector;
use Klaxon\Laravel\Report\ReportConfig;
use Klaxon\Laravel\Report\ReportSender;
use Klaxon\Laravel\Tests\Concerns\BuildsReports;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PDO;
use RuntimeException;

/**
 * Body of the status report (protocol 7.1, 7.2; ZADANI-STAV 3.4-3.6, acceptance criterion 2): the shape the server
 * expects, no secret value from the fixture, every collector failing on its own, checks that leave no trace in the
 * application (no query events, breadcrumbs or log lines), and defaults for a config without the "report" section.
 */
class ReportPayloadTest extends TestCase
{
    use BuildsReports;

    protected bool $realQueue = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->enableReport();
    }

    public function test_the_report_has_the_shape_of_protocol_7(): void
    {
        $this->useFixtureApp();
        $this->createFailedJobsTable();
        DB::table('failed_jobs')->insert([
            ['uuid' => 'a', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subHours(2)],
            ['uuid' => 'b', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subDays(3)],
        ]);
        DB::table('jobs')->insert(['queue' => 'default', 'payload' => '{}', 'attempts' => 0, 'available_at' => time(), 'created_at' => time()]);

        $report = $this->buildReport();

        $this->assertSame(['sdk', 'reported_at', 'interval_minutes', 'environment', 'release', 'runtime', 'services', 'resources', 'checks', 'packages'], array_keys($report));
        $this->assertSame(['name' => 'klaxon-laravel', 'version' => Klaxon::VERSION], $report['sdk']);
        $this->assertSame('0.2.0', Klaxon::VERSION);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{3}Z$/', $report['reported_at']);
        $this->assertSame(60, $report['interval_minutes']);
        $this->assertSame('production', $report['environment']);
        $this->assertSame('1.0.28', $report['release']);

        $runtime = $report['runtime'];
        $this->assertSame(['php', 'sapi', 'laravel', 'hostname', 'os', 'extensions', 'ini'], array_keys($runtime));
        $this->assertSame(PHP_VERSION, $runtime['php']);
        $this->assertSame('cli', $runtime['sapi'], 'From the scheduler it is the CLI - the server must know.');
        $this->assertSame($this->app->version(), $runtime['laravel']);
        $this->assertSame(['family', 'id', 'version', 'name', 'kernel', 'arch'], array_keys($runtime['os']));
        $this->assertSame(PHP_OS_FAMILY, $runtime['os']['family']);
        $this->assertSame(phpversion('json'), $runtime['extensions']['json']);
        $this->assertSame(RuntimeCollector::INI, array_keys($runtime['ini']));
        $this->assertSame((string) ini_get('memory_limit'), $runtime['ini']['memory_limit']);

        $sqlite = DB::connection()->getPdo()->getAttribute(PDO::ATTR_SERVER_VERSION);
        $this->assertSame([['type' => 'database', 'product' => 'sqlite', 'version' => $sqlite]], $report['services']);

        $resources = $report['resources'];
        $this->assertIsInt($resources['disk']['total_bytes']);
        $this->assertLessThanOrEqual($resources['disk']['total_bytes'], $resources['disk']['free_bytes']);
        $this->assertIsInt($resources['cpus']);
        $this->assertIsInt($resources['logs_bytes']);
        if (PHP_OS_FAMILY === 'Linux') {
            $this->assertCount(3, $resources['load']);
            $this->assertIsInt($resources['memory']['available_bytes']);
        } elseif (PHP_OS_FAMILY === 'Windows') {
            $this->assertNull($resources['load'], 'Windows has no load average.');
            $this->assertArrayNotHasKey('memory', $resources, 'Windows has no /proc/meminfo.');
        }

        $checks = $report['checks'];
        $this->assertSame(['database', 'cache', 'storage', 'queue', 'failed_jobs', 'app'], array_keys($checks));
        $this->assertSame('ok', $checks['database']['status']);
        $this->assertIsFloat($checks['database']['duration_ms']);
        $this->assertSame(['status' => 'ok', 'driver' => 'array'], $checks['cache']);
        $this->assertSame(['status' => 'ok'], $checks['storage']);
        $this->assertSame(['status' => 'ok', 'driver' => 'database', 'pending' => 1], $checks['queue']);
        $this->assertSame(['status' => 'ok', 'last_24h' => 1, 'total' => 2], $checks['failed_jobs']);
        $this->assertSame(['debug', 'maintenance', 'config_cached', 'routes_cached'], array_keys($checks['app']));
        $this->assertSame((bool) config('app.debug'), $checks['app']['debug']);
        $this->assertFalse($checks['app']['maintenance']);
        $this->assertFalse($checks['app']['config_cached']);

        $this->assertCount(14, $report['packages'], '6 Composer + 8 npm packages of the fixture application.');
        foreach ($report['packages'] as $package) {
            $this->assertSame(['ecosystem', 'name', 'version', 'dev', 'direct', 'public'], array_keys($package));
            $this->assertContains($package['ecosystem'], ['composer', 'npm']);
            $this->assertIsString($package['name']);
            $this->assertIsString($package['version']);
            $this->assertIsBool($package['dev']);
            $this->assertIsBool($package['direct']);
            $this->assertIsBool($package['public']);
        }

        $json = json_encode($report);
        $this->assertLessThan(1024 * 1024, strlen((string) gzencode((string) $json)), 'Within the body limit of protocol 7.2.');
    }

    public function test_nothing_secret_from_the_fixture_reaches_the_report(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/Fixtures/report-secrets.json'), true);
        $this->useFixtureApp();

        config()->set('app.key', $fixture['app_key']);
        foreach ($fixture['env'] as $name => $value) {
            putenv("{$name}={$value}");
            $_ENV[$name] = $_SERVER[$name] = $value;
        }

        // A database that cannot be opened - its driver message names the file, i.e. the database.
        config()->set('database.connections.secret', $fixture['database']);
        config()->set('database.connections.mysql', $fixture['mysql']);
        config()->set('database.default', 'secret');
        config()->set('queue.connections.database.connection', 'secret');
        config()->set('queue.failed', ['driver' => 'database-uuids', 'database' => 'secret', 'table' => 'failed_jobs']);
        // Redis with credentials behind the cache - it does not answer either.
        config()->set('database.redis.default', $fixture['redis']);
        config()->set('cache.default', 'redis');
        config()->set('cache.stores.redis', ['driver' => 'redis', 'connection' => 'default']);
        $this->fakeReportServer();

        try {
            $report = $this->buildReport();
            $this->app->make(ReportSender::class)->send(microtime(true) + 30);
        } finally {
            foreach (array_keys($fixture['env']) as $name) {
                putenv($name);
                unset($_ENV[$name], $_SERVER[$name]);
            }
        }

        $raw = (string) json_encode($report, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('SECRET', $raw);
        $this->assertStringNotContainsString(self::KEY, $raw);

        // The failures are reported - only without their texts.
        $this->assertSame(['status' => 'fail'], $report['checks']['database']);
        $this->assertSame('fail', $report['checks']['queue']['status'], 'Its database does not answer.');
        $this->assertSame(['status' => 'unknown'], $report['checks']['failed_jobs']);
        $this->assertSame(['status' => 'fail', 'driver' => 'redis'], $report['checks']['cache']);
        $this->assertSame([], $report['services'], 'Neither the database nor Redis answered.');

        // Private packages are sent, marked; their URLs are not.
        $billing = collect($report['packages'])->firstWhere('name', 'acme/billing');
        $this->assertFalse($billing['public']);

        // Nor in what went over the wire.
        $this->assertCount(1, $this->sentReports());
        $this->assertStringNotContainsString('SECRET', implode("\n", $this->sentBodies()));
        $this->assertStringNotContainsString(self::KEY, implode("\n", $this->sentBodies()));
    }

    public function test_a_failing_collector_leaves_out_only_its_own_field(): void
    {
        $this->useFixtureApp();

        // Laravel turns warnings into exceptions - exactly what an unguarded read of /proc or os-release would do.
        try {
            file_get_contents('/definitely/missing/os-release');
            $this->fail('The warning should have become an ErrorException.');
        } catch (ErrorException) {
            // as expected
        }

        $this->app->bind(OsCollector::class, fn () => new class implements Collector
        {
            public function collect(Backends $backends): mixed
            {
                return file_get_contents('/definitely/missing/os-release');
            }
        });
        $this->app->bind(DatabaseCheck::class, fn () => new class implements Collector
        {
            public function collect(Backends $backends): mixed
            {
                throw new RuntimeException('SQLSTATE[HY000] [2002] Connection refused (SECRET-db-host:3306)');
            }
        });

        $report = $this->buildReport();

        $this->assertArrayNotHasKey('os', $report['runtime'], 'The failed field is missing.');
        $this->assertSame(PHP_VERSION, $report['runtime']['php'], 'The rest of the collector group is there.');
        $this->assertSame(['status' => 'unknown'], $report['checks']['database'], 'A failed check is "unknown".');
        $this->assertSame('ok', $report['checks']['cache']['status']);
        $this->assertSame('ok', $report['checks']['queue']['status']);
        $this->assertCount(14, $report['packages']);
        $this->assertStringNotContainsString('SECRET', (string) json_encode($report));
        $this->assertSame([], $this->internalErrors, 'A failing collector is not logged - it would repeat every hour.');
    }

    #[DefineEnvironment('withQueryBreadcrumbs')]
    public function test_the_checks_leave_no_query_events_breadcrumbs_or_log_lines(): void
    {
        $this->createFailedJobsTable();
        Schema::create('cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->mediumText('value');
            $table->integer('expiration');
        });
        config()->set('cache.default', 'database');
        config()->set('cache.stores.database', ['driver' => 'database', 'connection' => 'testing', 'table' => 'cache']);

        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });
        $logged = 0;
        Event::listen(MessageLogged::class, function () use (&$logged) {
            $logged++;
        });

        $report = $this->buildReport();

        // The checks really used the database (cache, queue, failed jobs) ...
        $this->assertSame(['status' => 'ok', 'driver' => 'database'], $report['checks']['cache']);
        $this->assertSame('ok', $report['checks']['queue']['status']);
        $this->assertSame('ok', $report['checks']['failed_jobs']['status']);
        $this->assertSame(0, DB::table('cache')->count(), 'Its own cache key is deleted again.');

        // ... and left no trace (the setup queries above did, as they should).
        $this->assertNotSame([], $this->app->make(Breadcrumbs::class)->all(), 'Query breadcrumbs are on.');
        $this->app->make(Breadcrumbs::class)->clear();
        $queries = 0;
        $this->buildReport();
        $this->assertSame(0, $queries, 'No QueryExecuted - no query listener of the application sees the checks.');
        $this->assertSame(0, $logged);
        $this->assertSame([], $this->app->make(Breadcrumbs::class)->all());
        $this->assertSame(0, $this->app->make(Outbox::class)->pendingCount(), 'Nothing captured as an error.');

        // The application's connection has its event dispatcher back.
        DB::table('jobs')->count();
        $this->assertSame(1, $queries);
    }

    public function test_without_checks_the_report_touches_no_database_cache_or_queue(): void
    {
        config()->set('klaxon.report.checks', false);
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $report = $this->buildReport();

        $this->assertArrayNotHasKey('checks', $report);
        $this->assertArrayNotHasKey('services', $report);
        $this->assertArrayHasKey('runtime', $report);
        $this->assertArrayHasKey('resources', $report);
        $this->assertArrayHasKey('packages', $report);
        $this->assertSame(0, $queries);
    }

    public function test_without_packages_the_field_is_left_out_so_the_server_keeps_the_previous_list(): void
    {
        config()->set('klaxon.report.packages', false);

        $this->assertArrayNotHasKey('packages', $this->buildReport());
    }

    public function test_a_broken_npm_lock_leaves_out_all_packages_rather_than_report_them_removed(): void
    {
        $this->useFixtureApp();
        $lock = dirname($this->fallbackPath).DIRECTORY_SEPARATOR.'package-lock.json';
        @mkdir(dirname($lock), 0775, true);
        file_put_contents($lock, '{"lockfileVersion": 3, "packages": {');
        config()->set('klaxon.report.npm_lock', $lock);

        $report = $this->buildReport();

        $this->assertArrayNotHasKey('packages', $report);
        $this->assertSame('ok', $report['checks']['database']['status'], 'The rest of the report is there.');
    }

    public function test_no_connection_or_check_starts_after_the_deadline(): void
    {
        $this->createFailedJobsTable();
        $queries = 0;
        DB::listen(function () use (&$queries) {
            $queries++;
        });

        $report = $this->buildReport(seconds: 0);

        $this->assertSame(['status' => 'unknown'], $report['checks']['database']);
        $this->assertSame('unknown', $report['checks']['cache']['status']);
        $this->assertSame('unknown', $report['checks']['queue']['status']);
        $this->assertSame(['status' => 'unknown'], $report['checks']['failed_jobs']);
        $this->assertSame([], $report['services']);
        $this->assertSame(['status' => 'ok'], $report['checks']['storage'], 'Local checks still run.');
        $this->assertArrayHasKey('packages', $report);
        $this->assertSame(0, $queries);
    }

    public function test_a_config_published_before_the_report_existed_uses_the_defaults(): void
    {
        // mergeConfigFrom merges only the first level; a config cached before the upgrade has no section at all.
        $config = config('klaxon');
        unset($config['report']);
        config()->set('klaxon', $config);

        $defaults = ReportConfig::from(config('klaxon'));
        $this->assertTrue($defaults->enabled);
        $this->assertNull($defaults->interval);
        $this->assertTrue($defaults->packages);
        $this->assertNull($defaults->npmLock);
        $this->assertTrue($defaults->checks);

        $report = $this->buildReport();
        $this->assertSame(60, $report['interval_minutes']);
        $this->assertArrayHasKey('checks', $report);
        $this->assertArrayHasKey('packages', $report);

        // A section published with only some keys: the missing ones are defaults too.
        config()->set('klaxon.report', ['interval' => '30']);
        $partial = ReportConfig::from(config('klaxon'));
        $this->assertTrue($partial->enabled);
        $this->assertSame(30, $partial->interval);
        $this->assertTrue($partial->checks);
        $this->assertSame(30, $this->buildReport()['interval_minutes']);
    }

    /** @param  \Illuminate\Foundation\Application  $app */
    protected function withQueryBreadcrumbs($app): void
    {
        $app['config']->set('klaxon.breadcrumbs.queries', true);
    }
}
