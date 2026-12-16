<?php

namespace Klaxon\Laravel\Report\Checks;

use Illuminate\Contracts\Foundation\Application;
use Klaxon\Laravel\Report\BackendUnavailable;
use Klaxon\Laravel\Report\Backends;
use Klaxon\Laravel\Report\Collector;
use Throwable;

/**
 * checks.cache (protocol 7.1): writes, reads and deletes its own key in the default cache store. Directly on the
 * store, not the repository - no cache events (Telescope, listeners) for the check.
 */
final class CacheCheck implements Collector
{
    public function __construct(private readonly Application $app) {}

    /** @return array<string, mixed> */
    public function collect(Backends $backends): array
    {
        $store = (string) $this->app->make('config')->get('cache.default');
        $driver = $this->app->make('config')->get("cache.stores.{$store}.driver");
        $result = ['status' => 'unknown', 'driver' => is_string($driver) ? $driver : null];

        // The "null" store stores nothing on purpose - there is nothing to check.
        if ($driver === 'null') {
            return $result;
        }

        try {
            $works = $backends->withCacheStore($store, function () use ($store): bool {
                $cache = $this->app->make('cache')->store($store)->getStore();
                $key = 'klaxon:report-check:'.bin2hex(random_bytes(8));
                $value = bin2hex(random_bytes(8));

                $cache->put($key, $value, 60);

                try {
                    return $cache->get($key) === $value;
                } finally {
                    $cache->forget($key);
                }
            });

            $result['status'] = $works ? 'ok' : 'fail';
        } catch (BackendUnavailable $unavailable) {
            // Its database or Redis did not answer the probe = the cache cannot work; no time left = unknown.
            $result['status'] = $unavailable->unreachable ? 'fail' : 'unknown';
        } catch (Throwable) {
            $result['status'] = 'fail';
        }

        return $result;
    }
}
