<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Klaxon\Laravel\KlaxonServiceProvider;
use Klaxon\Laravel\Queue\Outbox;
use Klaxon\Laravel\Queue\SendEvents;
use Klaxon\Laravel\Support\InternalError;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * Shared base: the library is configured (URL, key) and captures even in tests; the fallback has its own temporary
 * directory per test; the app queue is "database" - faked (Queue::fake) or, with $realQueue, real in SQLite.
 * Internal library errors are collected in $internalErrors instead of error_log().
 */
abstract class TestCase extends Orchestra
{
    public const KEY = 'klx_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected string $fallbackPath;

    /** A real database queue instead of Queue::fake (processing without a worker, poke). */
    protected bool $realQueue = false;

    /** @var list<string> */
    protected array $internalErrors = [];

    protected function setUp(): void
    {
        InternalError::reset();
        InternalError::$writer = function (string $line): void {
            $this->internalErrors[] = $line;
        };

        parent::setUp();

        if ($this->realQueue) {
            Schema::create('jobs', function (Blueprint $table) {
                $table->id();
                $table->string('queue')->index();
                $table->longText('payload');
                $table->unsignedTinyInteger('attempts');
                $table->unsignedInteger('reserved_at')->nullable();
                $table->unsignedInteger('available_at');
                $table->unsignedInteger('created_at');
            });
        } else {
            // Only the Klaxon job is faked; "application" jobs run normally in tests.
            Queue::fake([SendEvents::class]);
        }
    }

    protected function tearDown(): void
    {
        // Push what waits in memory now - not in register_shutdown_function after the application is gone.
        $this->app?->make(Outbox::class)->flush();

        parent::tearDown();

        (new Filesystem)->deleteDirectory(dirname($this->fallbackPath));
        InternalError::$writer = null;
        InternalError::reset();
    }

    protected function getPackageProviders($app): array
    {
        return [KlaxonServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->fallbackPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'klaxon-tests-'.bin2hex(random_bytes(6)).DIRECTORY_SEPARATOR.'klaxon';

        $app['config']->set('klaxon.url', 'https://klaxon.test');
        $app['config']->set('klaxon.key', self::KEY);
        $app['config']->set('klaxon.environment', 'production');
        $app['config']->set('klaxon.release', '1.0.28');
        $app['config']->set('klaxon.capture_in_tests', true);
        $app['config']->set('klaxon.fallback.path', $this->fallbackPath);
        // The status report has its own tests (Report*Test, they switch it on); elsewhere it would add requests.
        $app['config']->set('klaxon.report.enabled', false);
        // Frames from tests/ are "application" frames, frames from vendor/ are not.
        $app['config']->set('klaxon.base_path', dirname(__DIR__));

        $app['config']->set('database.default', 'testing');
        $app['config']->set('queue.default', 'database');
        $app['config']->set('klaxon.queue.connection', 'database');
        $app['config']->set('queue.connections.database', [
            'driver' => 'database', 'connection' => 'testing', 'table' => 'jobs', 'queue' => 'default',
            'retry_after' => 90, 'after_commit' => false,
        ]);
    }
}
