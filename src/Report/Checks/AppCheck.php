<?php

namespace Klaxon\Laravel\Report\Checks;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Contracts\Foundation\CachesConfiguration;
use Illuminate\Contracts\Foundation\CachesRoutes;
use Klaxon\Laravel\Report\Backends;
use Klaxon\Laravel\Report\Collector;
use Klaxon\Laravel\Report\Safely;

/**
 * checks.app (protocol 7.1): debug mode, maintenance mode, cached configuration and routes - each value on its own.
 */
final class AppCheck implements Collector
{
    public function __construct(private readonly Application $app) {}

    /** @return array<string, bool|null> */
    public function collect(Backends $backends): array
    {
        return [
            'debug' => Safely::call(fn () => (bool) $this->app->make('config')->get('app.debug')),
            'maintenance' => Safely::call(fn () => $this->maintenance($backends)),
            'config_cached' => Safely::call(fn () => $this->app instanceof CachesConfiguration ? $this->app->configurationIsCached() : null),
            'routes_cached' => Safely::call(fn () => $this->app instanceof CachesRoutes ? $this->app->routesAreCached() : null),
        ];
    }

    private function maintenance(Backends $backends): bool
    {
        $config = $this->app->make('config');

        // The "cache" driver keeps the flag in a cache store - guarded like any other use of its backend.
        if ($config->get('app.maintenance.driver') === 'cache') {
            $store = $config->get('app.maintenance.store');

            return $backends->withCacheStore(is_string($store) ? $store : null, fn () => $this->app->isDownForMaintenance());
        }

        return $this->app->isDownForMaintenance();
    }
}
