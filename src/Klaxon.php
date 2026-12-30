<?php

namespace Klaxon\Laravel;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Log\Events\MessageLogged;
use Klaxon\Laravel\Capture\Breadcrumbs;
use Klaxon\Laravel\Capture\EventBuilder;
use Klaxon\Laravel\Queue\Outbox;
use Klaxon\Laravel\Queue\SendEvents;
use Klaxon\Laravel\Support\Fingerprint;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Support\ReleaseDetector;
use Monolog\Handler\NullHandler;
use Throwable;

/**
 * Library core: decides whether to capture and hands a captured error to the Outbox, which at the end of the
 * request, command or job pushes it to the application queue (the SendEvents job sends it).
 *
 * Inviolable rules (spec 7.1): never throw an exception into the application, no network during capture,
 * no recursion (a library error or a sending error is neither captured nor logged through the Laravel logger).
 */
final class Klaxon
{
    public const SDK_NAME = 'klaxon-laravel';

    public const VERSION = '0.3.1';

    public const LEVELS = [
        'debug' => 100, 'info' => 200, 'notice' => 250, 'warning' => 300,
        'error' => 400, 'critical' => 500, 'alert' => 550, 'emergency' => 600,
    ];

    private bool $capturing = false;

    /** Sending is in progress (SendEvents job, klaxon:flush, poke) - whatever is logged meanwhile is not captured. */
    private int $sending = 0;

    /** @var array<string, mixed>|null */
    private ?array $job = null;

    private bool $releaseResolved = false;

    private ?string $release = null;

    public function __construct(private readonly Application $app) {}

    /** Is the library configured: enabled, with a server address and a key (spec 7.1, item 5)? */
    public function configured(): bool
    {
        $config = $this->config();

        return filter_var($config['enabled'] ?? true, FILTER_VALIDATE_BOOL)
            && is_string($config['url'] ?? null) && trim($config['url']) !== ''
            && is_string($config['key'] ?? null) && trim($config['key']) !== '';
    }

    /** Is capturing on? Also not during the host application's tests unless the config explicitly allows it. */
    public function active(): bool
    {
        if (! $this->configured()) {
            return false;
        }

        return ! $this->app->runningUnitTests() || (bool) ($this->config()['capture_in_tests'] ?? false);
    }

    /** MessageLogged listener: reported exceptions (report(), unhandled) as well as manual Log::error(). */
    public function handleLog(MessageLogged $log): void
    {
        if ($this->capturing || $this->sending > 0) {
            return; // recursion: something logged during capturing or sending
        }

        $this->capturing = true;

        try {
            if ($this->discardedDeprecation()) {
                return; // not even a breadcrumb: an outdated package would push everything else out of the trail
            }

            $context = is_array($log->context) ? $log->context : [];
            $exception = ($context['exception'] ?? null) instanceof Throwable ? $context['exception'] : null;
            $message = is_string($log->message) ? $log->message : (string) json_encode($log->message);

            if (! $this->reaches((string) $log->level)) {
                if ($this->config()['breadcrumbs']['logs'] ?? true) {
                    $data = $context;
                    unset($data['exception']);
                    $this->app->make(Breadcrumbs::class)->add('log', strtolower((string) $log->level), $message, $data);
                }

                return;
            }

            if ($exception !== null && ($this->ignored($exception) || $this->ownJobFailure($exception))) {
                return;
            }

            $fingerprint = $context['klaxon_fingerprint'] ?? null;

            $this->capture((string) $log->level, $message, $exception, $context, is_string($fingerprint) ? $fingerprint : null);
        } catch (Throwable $error) {
            InternalError::report($error);
        } finally {
            $this->capturing = false;
        }
    }

    /**
     * Hands the error to the in-memory Outbox - never touches the network. A repeat of the same error is only counted.
     *
     * @param  array<mixed>  $context
     */
    public function capture(string $level, string $message, ?Throwable $exception = null, array $context = [], ?string $fingerprint = null): void
    {
        $builder = $this->app->make(EventBuilder::class);
        $event = $builder->core($level, $message, $exception, $fingerprint);
        $hash = Fingerprint::compute($event);

        $outbox = $this->app->make(Outbox::class);
        if ($outbox->repeat($hash, (string) $event['occurred_at'])) {
            return;
        }

        $outbox->add($hash, $builder->complete($event, $context));
    }

    /** Sending started (true) or finished (false); can be nested (a poke runs the job). */
    public function sending(bool $active): void
    {
        $this->sending = max(0, $this->sending + ($active ? 1 : -1));
    }

    /**
     * Failure of our own job reported by the worker (timed out, too many attempts). The job itself never throws;
     * this would otherwise create another job and a loop.
     */
    public function ownJobFailure(Throwable $exception): bool
    {
        if (($this->job['class'] ?? null) === SendEvents::class) {
            return true;
        }

        $job = property_exists($exception, 'job') ? $exception->job : null;

        try {
            return is_object($job) && method_exists($job, 'resolveName') && $job->resolveName() === SendEvents::class;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Is a PHP deprecation being logged that the application throws away (LOG_DEPRECATIONS_CHANNEL=null, Laravel's
     * default)? Laravel announces it anyway - NullHandler "handles" every record - and MessageLogged does not name the
     * channel, so the deprecation is recognised by its caller. Laravel sets the channel up right before the first
     * deprecation; until then nothing is examined.
     */
    private function discardedDeprecation(): bool
    {
        $handler = $this->app->make('config')->get('logging.channels.deprecations.handler');
        if (! is_string($handler) || ! is_a($handler, NullHandler::class, true)) {
            return false;
        }

        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 25) as $frame) {
            if (($frame['class'] ?? null) === HandleExceptions::class && $frame['function'] === 'handleDeprecationError') {
                return true;
            }
        }

        return false;
    }

    public function reaches(string $level): bool
    {
        $minimum = self::LEVELS[strtolower((string) ($this->config()['level'] ?? 'warning'))] ?? self::LEVELS['warning'];

        return (self::LEVELS[strtolower($level)] ?? self::LEVELS['error']) >= $minimum;
    }

    public function ignored(Throwable $exception): bool
    {
        foreach ((array) ($this->config()['ignore_exceptions'] ?? []) as $class) {
            if (is_string($class) && $exception instanceof $class) {
                return true;
            }
        }

        return false;
    }

    public function release(): ?string
    {
        if (! $this->releaseResolved) {
            $basePath = $this->config()['base_path'] ?? null;
            $this->release = ReleaseDetector::detect(
                $this->config()['release'] ?? null,
                is_string($basePath) && $basePath !== '' ? $basePath : $this->app->basePath(),
            );
            $this->releaseResolved = true;
        }

        return $this->release;
    }

    /** @param  array<string, mixed>|null  $job */
    public function setCurrentJob(?array $job): void
    {
        $this->job = $job;
    }

    /** @return array<string, mixed>|null */
    public function currentJob(): ?array
    {
        return $this->job;
    }

    /**
     * Ways Klaxon's queue gets processed (spec 7.4): queue = the application's worker, schedule = klaxon:flush
     * from the scheduler, poke = a poke from the server.
     *
     * @return list<string>
     */
    public function modes(): array
    {
        $config = $this->config();
        $modes = [];

        if ($this->app->make(Outbox::class)->queueUsable()) {
            $modes[] = 'queue';
        }

        if ($config['schedule'] ?? true) {
            $modes[] = 'schedule';
        }

        if (is_string($config['poke_secret'] ?? null) && $config['poke_secret'] !== '') {
            $modes[] = 'poke';
        }

        return $modes;
    }

    /** @return array<string, mixed> */
    public function config(): array
    {
        $config = $this->app->make('config')->get('klaxon');

        return is_array($config) ? $config : [];
    }
}
