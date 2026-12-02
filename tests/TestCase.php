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
 * Společný základ: knihovna je nastavená (URL, klíč) a zachytává i v testech; záloha má pro každý test vlastní
 * dočasný adresář; fronta aplikace je „database“ – podvržená (Queue::fake), nebo s $realQueue skutečná v SQLite.
 * Interní chyby knihovny se místo do error_log() sbírají do $internalErrors.
 */
abstract class TestCase extends Orchestra
{
    public const KEY = 'klx_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected string $fallbackPath;

    /** Skutečná databázová fronta místo Queue::fake (zpracování bez workeru, šťouchnutí). */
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
            // Podvrhne se jen úloha Klaxonu; úlohy „aplikace“ v testech normálně běží.
            Queue::fake([SendEvents::class]);
        }
    }

    protected function tearDown(): void
    {
        // Co čeká v paměti, vložit teď – ne až v register_shutdown_function po zrušení aplikace.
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
        // Rámce z tests/ jsou „aplikace“, rámce z vendor/ ne.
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
