<?php

namespace Klaxon\Laravel\Report\Checks;

use Illuminate\Contracts\Foundation\Application;
use Klaxon\Laravel\Report\Backends;
use Klaxon\Laravel\Report\Collector;

/**
 * checks.storage (protocol 7.1): storage/ and its directories the framework writes to (logs, cache, sessions,
 * compiled views) accept a file. Checked as the user the check runs as - from the scheduler that may not be the
 * web server's user.
 */
final class StorageCheck implements Collector
{
    private const DIRECTORIES = ['logs', 'framework/cache', 'framework/sessions', 'framework/views'];

    public function __construct(private readonly Application $app) {}

    /** @return array{status: string} */
    public function collect(Backends $backends): array
    {
        $root = $this->app->storagePath();
        if (! @is_dir($root)) {
            return ['status' => 'fail'];
        }

        $directories = [$root];
        foreach (self::DIRECTORIES as $directory) {
            $path = $this->app->storagePath($directory);
            if (@is_dir($path)) {
                $directories[] = $path;
            }
        }

        foreach ($directories as $directory) {
            $probe = $directory.DIRECTORY_SEPARATOR.'.klaxon-check-'.bin2hex(random_bytes(6));
            $written = @file_put_contents($probe, 'ok') === 2;
            @unlink($probe);

            if (! $written) {
                return ['status' => 'fail'];
            }
        }

        return ['status' => 'ok'];
    }
}
