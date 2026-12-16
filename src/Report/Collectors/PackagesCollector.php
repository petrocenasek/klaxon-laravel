<?php

namespace Klaxon\Laravel\Report\Collectors;

use Illuminate\Contracts\Foundation\Application;
use Klaxon\Laravel\Report\Backends;
use Klaxon\Laravel\Report\Collector;
use Klaxon\Laravel\Report\Packages\ComposerPackages;
use Klaxon\Laravel\Report\Packages\NpmPackages;
use Klaxon\Laravel\Report\ReportConfig;

/**
 * packages (protocol 7.2): Composer and npm together, at most 5,000. When either ecosystem fails, the whole field is
 * left out - the server then keeps the previous list instead of taking the missing packages as removed (and their
 * vulnerabilities as resolved).
 */
final class PackagesCollector implements Collector
{
    public const MAX = 5000;

    public function __construct(
        private readonly Application $app,
        private readonly ComposerPackages $composer,
    ) {}

    /** @return list<array<string, mixed>> */
    public function collect(Backends $backends): array
    {
        $config = ReportConfig::from((array) $this->app->make('config')->get('klaxon', []));
        $lock = $config->npmLock ?? $this->app->basePath('package-lock.json');

        return self::limit([...$this->composer->packages(), ...(new NpmPackages($lock))->packages()]);
    }

    /**
     * Over the limit the development packages go first - the server does not alert on them.
     *
     * @param  list<array<string, mixed>>  $packages
     * @return list<array<string, mixed>>
     */
    public static function limit(array $packages): array
    {
        if (count($packages) <= self::MAX) {
            return $packages;
        }

        usort($packages, fn (array $a, array $b) => (int) $a['dev'] <=> (int) $b['dev']);

        return array_slice($packages, 0, self::MAX);
    }
}
