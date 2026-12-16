<?php

namespace Klaxon\Laravel\Report\Collectors;

use Illuminate\Contracts\Foundation\Application;
use Klaxon\Laravel\Report\Backends;
use Klaxon\Laravel\Report\Collector;
use Klaxon\Laravel\Report\Safely;
use Klaxon\Laravel\Support\Text;

/**
 * runtime (protocol 7.1): PHP version and SAPI, Laravel, hostname, loaded extensions with versions, selected ini
 * settings. From the scheduler this is the CLI, not FPM - hence the SAPI, so the server does not judge the web by it.
 */
final class RuntimeCollector implements Collector
{
    public const INI = [
        'memory_limit', 'max_execution_time', 'upload_max_filesize', 'post_max_size',
        'display_errors', 'expose_php', 'opcache.enable',
    ];

    public function __construct(private readonly Application $app) {}

    /** @return array<string, mixed> */
    public function collect(Backends $backends): array
    {
        return [
            'php' => PHP_VERSION,
            'sapi' => PHP_SAPI,
            'laravel' => Safely::call(fn () => $this->app->version()),
            'hostname' => Safely::call(fn () => Text::limit((string) (gethostname() ?: ''), 128) ?: null),
            'extensions' => Safely::call(fn () => $this->extensions()),
            'ini' => Safely::call(fn () => $this->ini()),
        ];
    }

    /** @return array<string, string|null> extension (lowercase) => version */
    private function extensions(): array
    {
        $extensions = [];
        foreach ([...get_loaded_extensions(), ...get_loaded_extensions(true)] as $name) {
            if (! is_string($name) || $name === '') {
                continue;
            }

            $version = phpversion($name);
            $extensions[strtolower($name)] = is_string($version) && $version !== '' ? Text::limit($version, 64) : null;
        }

        ksort($extensions);

        return $extensions;
    }

    /** @return array<string, string|null> */
    private function ini(): array
    {
        if (! function_exists('ini_get')) {
            return [];
        }

        $values = [];
        foreach (self::INI as $key) {
            $value = @ini_get($key);
            $values[$key] = $value === false ? null : Text::limit((string) $value, 64);
        }

        return $values;
    }
}
