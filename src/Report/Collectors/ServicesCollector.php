<?php

namespace Klaxon\Laravel\Report\Collectors;

use Illuminate\Contracts\Foundation\Application;
use Klaxon\Laravel\Report\Backends;
use Klaxon\Laravel\Report\Collector;
use Klaxon\Laravel\Report\Safely;

/**
 * services (protocol 7.1, 7.2): the default database connection (product and server version as the server reports
 * it) and Redis, when the application uses it for the cache, the queue or the session. The version comes from the
 * probe connection - no query on the application's connection. A service that did not answer is left out.
 */
final class ServicesCollector implements Collector
{
    public function __construct(private readonly Application $app) {}

    /** @return list<array{type: string, product: string, version: string}> */
    public function collect(Backends $backends): array
    {
        $services = [];

        $database = Safely::call(fn () => $this->database($backends));
        if ($database !== null) {
            $services[] = $database;
        }

        foreach (Safely::call(fn () => $this->redisConnections(), []) as $name) {
            $version = Safely::call(fn () => $backends->redis($name)['version']);
            if (is_string($version) && $version !== '') {
                $services[] = ['type' => 'redis', 'product' => 'redis', 'version' => $version];
            }
        }

        // Cache and queue on the same Redis = one service.
        return array_values(array_unique($services, SORT_REGULAR));
    }

    /** @return array{type: string, product: string, version: string}|null */
    private function database(Backends $backends): ?array
    {
        $probe = $backends->database();
        if (! is_string($probe['version'])) {
            return null;
        }

        $product = match ($probe['driver']) {
            'mysql' => stripos($probe['version'], 'mariadb') !== false ? 'mariadb' : 'mysql',
            'mariadb' => 'mariadb',
            'pgsql' => 'postgresql',
            'sqlite' => 'sqlite',
            'sqlsrv' => 'sqlsrv',
            default => null,
        };

        return $product === null ? null : ['type' => 'database', 'product' => $product, 'version' => $probe['version']];
    }

    /** @return list<string> Redis connections behind the default cache store, the default queue and the session */
    private function redisConnections(): array
    {
        $config = $this->app->make('config');
        $names = [];

        $cache = $config->get('cache.stores.'.$config->get('cache.default'));
        if (is_array($cache) && ($cache['driver'] ?? null) === 'redis') {
            $names[] = $cache['connection'] ?? 'default';
        }

        $queue = $config->get('queue.connections.'.$config->get('queue.default'));
        if (is_array($queue) && ($queue['driver'] ?? null) === 'redis') {
            $names[] = $queue['connection'] ?? 'default';
        }

        if ($config->get('session.driver') === 'redis') {
            $names[] = $config->get('session.connection') ?: 'default';
        }

        $names = array_filter($names, fn ($name) => is_string($name) && $name !== '');

        return array_values(array_unique($names));
    }
}
