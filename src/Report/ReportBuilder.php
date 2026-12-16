<?php

namespace Klaxon\Laravel\Report;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Arr;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Report\Checks\AppCheck;
use Klaxon\Laravel\Report\Checks\CacheCheck;
use Klaxon\Laravel\Report\Checks\DatabaseCheck;
use Klaxon\Laravel\Report\Checks\FailedJobsCheck;
use Klaxon\Laravel\Report\Checks\QueueCheck;
use Klaxon\Laravel\Report\Checks\StorageCheck;
use Klaxon\Laravel\Report\Collectors\MemoryCollector;
use Klaxon\Laravel\Report\Collectors\OsCollector;
use Klaxon\Laravel\Report\Collectors\PackagesCollector;
use Klaxon\Laravel\Report\Collectors\ResourcesCollector;
use Klaxon\Laravel\Report\Collectors\RuntimeCollector;
use Klaxon\Laravel\Report\Collectors\ServicesCollector;
use Klaxon\Laravel\Support\Text;
use Throwable;

/**
 * Body of POST /api/v1/report (protocol 7.1; spec ZADANI-STAV 3). Runs the collectors one by one, each failing on its
 * own: an exception leaves its field out, or turns its check into "unknown"; the rest of the report still goes out.
 * Collectors are taken from the container, so a test (or an application) can replace one.
 */
final class ReportBuilder
{
    /** Local collectors: files and PHP only, nothing over the network. In this order (cheap and important first). */
    private const LOCAL = [
        'runtime' => RuntimeCollector::class,
        'runtime.os' => OsCollector::class,
        'resources' => ResourcesCollector::class,
        'resources.memory' => MemoryCollector::class,
    ];

    /** Checks; "checks: false" in the config leaves them all out - together with the services they connect to. */
    private const CHECKS = [
        'checks.app' => AppCheck::class,
        'checks.storage' => StorageCheck::class,
        'checks.database' => DatabaseCheck::class,
        'services' => ServicesCollector::class,
        'checks.cache' => CacheCheck::class,
        'checks.queue' => QueueCheck::class,
        'checks.failed_jobs' => FailedJobsCheck::class,
    ];

    /** Key order of the result - as in the protocol, so that --dry-run reads well. */
    private const ORDER = [
        '' => ['sdk', 'reported_at', 'interval_minutes', 'environment', 'release', 'runtime', 'services', 'resources', 'checks', 'packages'],
        'runtime' => ['php', 'sapi', 'laravel', 'hostname', 'os', 'extensions', 'ini'],
        'resources' => ['disk', 'memory', 'load', 'cpus', 'logs_bytes'],
        'checks' => ['database', 'cache', 'storage', 'queue', 'failed_jobs', 'app'],
    ];

    public function __construct(
        private readonly Application $app,
        private readonly Klaxon $klaxon,
    ) {}

    /**
     * @param  float  $deadline  microtime(true) after which no further connection or check starts
     * @return array<string, mixed>
     */
    public function build(float $deadline, int $intervalMinutes): array
    {
        $config = ReportConfig::from($this->klaxon->config());
        $backends = new Backends($this->app, $deadline);

        $report = [
            'sdk' => ['name' => Klaxon::SDK_NAME, 'version' => Klaxon::VERSION],
            'reported_at' => Text::isoTime(),
            'interval_minutes' => $intervalMinutes,
            'environment' => Text::limit((string) ($this->klaxon->config()['environment'] ?? 'production'), 64),
            'release' => Safely::call(fn () => $this->release()),
        ];

        $collectors = self::LOCAL;
        if ($config->packages) {
            $collectors['packages'] = PackagesCollector::class;
        }
        if ($config->checks) {
            $collectors += self::CHECKS;
        }

        foreach ($collectors as $path => $class) {
            $value = $this->run($class, $backends, str_starts_with($path, 'checks.'));
            if ($value !== null) {
                Arr::set($report, $path, $value);
            }
        }

        return $this->ordered($report);
    }

    /**
     * @param  class-string<Collector>  $class
     * @param  bool  $check  a failed check is reported as "unknown", any other failed collector is left out
     */
    private function run(string $class, Backends $backends, bool $check): mixed
    {
        try {
            return $this->app->make($class)->collect($backends);
        } catch (Throwable) {
            // Nothing from the exception is sent (it may contain hosts or credentials) and nothing is logged.
            return $check ? ['status' => 'unknown'] : null;
        }
    }

    private function release(): ?string
    {
        $release = $this->klaxon->release();

        return $release === null ? null : Text::limit($release, 128);
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function ordered(array $report): array
    {
        foreach (self::ORDER as $path => $keys) {
            $section = $path === '' ? $report : ($report[$path] ?? null);
            if (! is_array($section)) {
                continue;
            }

            $section = array_replace(array_intersect_key(array_flip($keys), $section), $section);
            if ($path === '') {
                $report = $section;
            } else {
                $report[$path] = $section;
            }
        }

        return $report;
    }
}
