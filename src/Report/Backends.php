<?php

namespace Klaxon\Laravel\Report;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\ConfigurationUrlParser;
use PDO;
use Throwable;

/**
 * Access to the application's database and Redis for one report (spec ZADANI-STAV 3.3, 3.4).
 *
 * Time: a poke has to fit into the server's 10 s timeout, and an application connection may have no connect timeout
 * at all (PDO waits default_socket_timeout, 60 s). So every connection is first probed through a separate connection
 * with a 1 s connect timeout - Laravel's connector retries a timed-out connect once, so at most about 2 s - and only
 * when the probe succeeds does a check use the application's own connection. No probe starts after the deadline.
 *
 * Side effects: probes have no event dispatcher, and while a check uses an application connection its dispatcher is
 * detached - the queries create no QueryExecuted, so no breadcrumbs, no log lines from query listeners, no Telescope.
 */
final class Backends
{
    /** Seconds to connect (and for Redis to read) in a probe. */
    public const CONNECT_TIMEOUT = 1;

    /** @var array<string, array{reachable: bool|null, duration_ms: float|null, version: string|null, driver: string|null}> */
    private array $databases = [];

    /** @var array<string, array{reachable: bool|null, version: string|null}> */
    private array $redis = [];

    public function __construct(
        private readonly Application $app,
        /** microtime(true) after which no further probe or check starts */
        private readonly float $deadline,
    ) {}

    public function hasTime(): bool
    {
        return microtime(true) < $this->deadline;
    }

    /**
     * Probe of a database connection (null = the default one): reachable (null = not determined), duration of
     * "select 1", server version as the server reports it, driver.
     *
     * @return array{reachable: bool|null, duration_ms: float|null, version: string|null, driver: string|null}
     */
    public function database(?string $name = null): array
    {
        $name = $this->databaseName($name);

        return $this->databases[$name] ??= $this->probeDatabase($name);
    }

    /**
     * Runs $callback with the application's own connection once the probe has reached it, with the connection's
     * event dispatcher detached.
     *
     * @template T
     *
     * @param  callable(\Illuminate\Database\Connection): T  $callback
     * @return T
     *
     * @throws BackendUnavailable
     */
    public function withDatabase(?string $name, callable $callback): mixed
    {
        $probe = $this->database($name);
        if ($probe['reachable'] !== true || ! $this->hasTime()) {
            throw new BackendUnavailable($probe['reachable'] === false);
        }

        $connection = $this->app->make('db')->connection($this->databaseName($name));
        $events = $connection->getEventDispatcher();
        $connection->unsetEventDispatcher();

        try {
            return $callback($connection);
        } finally {
            if ($events !== null) {
                $connection->setEventDispatcher($events);
            }
        }
    }

    /** @return array{reachable: bool|null, version: string|null} */
    public function redis(string $name): array
    {
        return $this->redis[$name] ??= $this->probeRedis($name);
    }

    /**
     * Runs $callback once the probe has reached the Redis connection, with the application connection's event
     * dispatcher detached (Telescope and the like enable Redis events).
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws BackendUnavailable
     */
    public function withRedis(string $name, callable $callback): mixed
    {
        $probe = $this->redis($name);
        if ($probe['reachable'] !== true || ! $this->hasTime()) {
            throw new BackendUnavailable($probe['reachable'] === false);
        }

        $connection = $this->app->make('redis')->connection($name);
        $events = $connection->getEventDispatcher();
        $connection->unsetEventDispatcher();

        try {
            return $callback();
        } finally {
            if ($events !== null) {
                $connection->setEventDispatcher($events);
            }
        }
    }

    /**
     * Runs $callback that uses a cache store, guarded by the store's backend.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws BackendUnavailable
     */
    public function withCacheStore(?string $store, callable $callback): mixed
    {
        $store = $store ?: (string) $this->config('cache.default');
        $config = $this->config("cache.stores.{$store}");
        $driver = is_array($config) ? ($config['driver'] ?? null) : null;
        $connection = is_array($config) ? ($config['connection'] ?? null) : null;

        return match ($driver) {
            'database' => $this->withDatabase(is_string($connection) ? $connection : null, fn () => $callback()),
            'redis' => $this->withRedis(is_string($connection) && $connection !== '' ? $connection : 'default', $callback),
            default => $this->hasTime() ? $callback() : throw new BackendUnavailable(false),
        };
    }

    /**
     * Runs $callback that uses a queue connection, guarded by the connection's backend.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     *
     * @throws BackendUnavailable
     */
    public function withQueueConnection(string $name, callable $callback): mixed
    {
        $config = $this->config("queue.connections.{$name}");
        $driver = is_array($config) ? ($config['driver'] ?? null) : null;
        $connection = is_array($config) ? ($config['connection'] ?? null) : null;

        return match ($driver) {
            'database' => $this->withDatabase(is_string($connection) ? $connection : null, fn () => $callback()),
            'redis' => $this->withRedis(is_string($connection) && $connection !== '' ? $connection : 'default', $callback),
            default => $this->hasTime() ? $callback() : throw new BackendUnavailable(false),
        };
    }

    private function databaseName(?string $name): string
    {
        return is_string($name) && $name !== '' ? $name : (string) $this->config('database.default');
    }

    /** @return array{reachable: bool|null, duration_ms: float|null, version: string|null, driver: string|null} */
    private function probeDatabase(string $name): array
    {
        $result = ['reachable' => null, 'duration_ms' => null, 'version' => null, 'driver' => null];

        $config = $this->config("database.connections.{$name}");
        if (! is_array($config)) {
            return $result;
        }

        $config = (new ConfigurationUrlParser)->parseConfiguration($config);
        $driver = is_string($config['driver'] ?? null) ? $config['driver'] : null;
        $result['driver'] = $driver;

        if ($driver === null || ! $this->hasTime()) {
            return $result;
        }

        $connection = null;
        $readTimeout = false;

        try {
            // A separate connection (not the application's) with a short connect timeout and no event dispatcher.
            if ($driver === 'sqlsrv') {
                $config['login_timeout'] = self::CONNECT_TIMEOUT;
            } else {
                $config['options'] = array_replace(is_array($config['options'] ?? null) ? $config['options'] : [], [PDO::ATTR_TIMEOUT => self::CONNECT_TIMEOUT]);
            }

            // PDO's timeout covers only the TCP connect for MySQL; a server that accepts but does not answer would
            // be waited for mysqlnd.net_read_timeout (a day). The value is taken when the connection is created.
            if (($driver === 'mysql' || $driver === 'mariadb') && function_exists('ini_set')) {
                $readTimeout = @ini_set('mysqlnd.net_read_timeout', (string) self::CONNECT_TIMEOUT);
            }

            $connection = $this->app->make('db.factory')->make($config, 'klaxon-probe');
            $pdo = $connection->getPdo();

            $started = hrtime(true);
            $statement = $pdo->query('select 1');
            if ($statement !== false) {
                $statement->fetchAll();
            }
            $result['duration_ms'] = round((hrtime(true) - $started) / 1e6, 2);
            $result['reachable'] = true;
            $result['version'] = Safely::call(fn () => $this->serverVersion($pdo));
        } catch (Throwable) {
            // The message is never kept: it may contain the host, the database name or the user.
            $result['reachable'] = false;
        } finally {
            if (is_string($readTimeout)) {
                @ini_set('mysqlnd.net_read_timeout', $readTimeout);
            }
            Safely::call(fn () => $connection?->disconnect());
        }

        return $result;
    }

    private function serverVersion(PDO $pdo): ?string
    {
        $version = $pdo->getAttribute(PDO::ATTR_SERVER_VERSION);
        if (! is_string($version) || trim($version) === '') {
            return null;
        }

        $version = trim($version);

        // MariaDB before 11 announces itself as "5.5.5-10.11.6-MariaDB-..." in the MySQL handshake.
        if (str_starts_with($version, '5.5.5-') && stripos($version, 'mariadb') !== false) {
            $version = substr($version, 6);
        }

        return substr($version, 0, 128);
    }

    /** @return array{reachable: bool|null, version: string|null} */
    private function probeRedis(string $name): array
    {
        $result = ['reachable' => null, 'version' => null];

        $config = $this->config('database.redis');
        if (! is_array($config) || ! is_array($config[$name] ?? null) || ! class_exists(RedisManager::class) || ! $this->hasTime()) {
            return $result;
        }

        // Short timeouts, no retries and no persistent connection - set both as connection parameters (predis) and
        // per-connection options, which take precedence in the phpredis connector.
        $limits = [
            'timeout' => self::CONNECT_TIMEOUT,
            'read_timeout' => self::CONNECT_TIMEOUT,
            'read_write_timeout' => self::CONNECT_TIMEOUT,
            'max_retries' => 0,
            'persistent' => false,
        ];
        $connection = array_replace($config[$name], $limits);
        unset($connection['retry']);
        $connection['options'] = array_replace(is_array($connection['options'] ?? null) ? $connection['options'] : [], $limits);

        $manager = null;

        try {
            $manager = new RedisManager($this->app, (string) ($config['client'] ?? 'phpredis'), [
                'options' => is_array($config['options'] ?? null) ? $config['options'] : [],
                $name => $connection,
            ]);

            $info = $manager->connection($name)->command('info', ['server']);
            $result['reachable'] = true;
            $result['version'] = $this->redisVersion($info);
        } catch (Throwable) {
            $result['reachable'] = false;
        } finally {
            Safely::call(fn () => $manager?->purge($name));
        }

        return $result;
    }

    /** "redis_version" from INFO - phpredis returns a flat array, predis one grouped by section. */
    private function redisVersion(mixed $info): ?string
    {
        if (! is_array($info)) {
            return null;
        }

        if (is_scalar($info['redis_version'] ?? null)) {
            return substr((string) $info['redis_version'], 0, 64);
        }

        foreach ($info as $section) {
            if (is_array($section) && is_scalar($section['redis_version'] ?? null)) {
                return substr((string) $section['redis_version'], 0, 64);
            }
        }

        return null;
    }

    private function config(string $key): mixed
    {
        return $this->app->make('config')->get($key);
    }
}
