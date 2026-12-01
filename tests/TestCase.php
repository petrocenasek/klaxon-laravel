<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Filesystem\Filesystem;
use Klaxon\Laravel\KlaxonServiceProvider;
use Klaxon\Laravel\Spool\Spool;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Transport\Lottery;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * Společný základ: knihovna je nastavená (URL, klíč) a zachytává i v testech; fronta má pro každý test
 * vlastní dočasný adresář. Interní chyby knihovny se místo do error_log() sbírají do $internalErrors.
 */
abstract class TestCase extends Orchestra
{
    public const KEY = 'klx_aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected string $spoolPath;

    /** @var list<string> */
    protected array $internalErrors = [];

    protected function setUp(): void
    {
        InternalError::reset();
        InternalError::$writer = function (string $line): void {
            $this->internalErrors[] = $line;
        };

        parent::setUp();
    }

    protected function tearDown(): void
    {
        // Opakování z paměti zapsat teď, ne až v register_shutdown_function po smazání adresáře.
        $this->app?->make(Spool::class)->flushPending();

        parent::tearDown();

        (new Filesystem)->deleteDirectory(dirname($this->spoolPath));
        InternalError::$writer = null;
        InternalError::reset();
        Lottery::$draw = null;
        Lottery::$finishesEarly = null;
    }

    protected function getPackageProviders($app): array
    {
        return [KlaxonServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $this->spoolPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'klaxon-tests-'.bin2hex(random_bytes(6)).DIRECTORY_SEPARATOR.'klaxon';

        $app['config']->set('klaxon.url', 'https://klaxon.test');
        $app['config']->set('klaxon.key', self::KEY);
        $app['config']->set('klaxon.environment', 'production');
        $app['config']->set('klaxon.release', '1.0.28');
        $app['config']->set('klaxon.capture_in_tests', true);
        $app['config']->set('klaxon.spool.path', $this->spoolPath);
        // Rámce z tests/ jsou „aplikace“, rámce z vendor/ ne.
        $app['config']->set('klaxon.base_path', dirname(__DIR__));
    }
}
