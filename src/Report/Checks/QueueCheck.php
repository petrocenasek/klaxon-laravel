<?php

namespace Klaxon\Laravel\Report\Checks;

use Illuminate\Contracts\Foundation\Application;
use Klaxon\Laravel\Report\BackendUnavailable;
use Klaxon\Laravel\Report\Backends;
use Klaxon\Laravel\Report\Collector;
use Throwable;

/**
 * checks.queue (protocol 7.1): length of the application's default queue (default connection, its default queue) -
 * not Klaxon's own queue, that one is in the heartbeat.
 */
final class QueueCheck implements Collector
{
    public function __construct(private readonly Application $app) {}

    /** @return array<string, mixed> */
    public function collect(Backends $backends): array
    {
        $name = (string) $this->app->make('config')->get('queue.default');
        $driver = $this->app->make('config')->get("queue.connections.{$name}.driver");
        $result = ['status' => 'unknown', 'driver' => is_string($driver) ? $driver : null, 'pending' => null];

        try {
            $size = $backends->withQueueConnection($name, fn () => $this->app->make('queue')->connection($name)->size());
            $result['status'] = 'ok';
            $result['pending'] = (int) $size;
        } catch (BackendUnavailable $unavailable) {
            $result['status'] = $unavailable->unreachable ? 'fail' : 'unknown';
        } catch (Throwable) {
            $result['status'] = 'fail';
        }

        return $result;
    }
}
