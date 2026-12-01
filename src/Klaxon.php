<?php

namespace Klaxon\Laravel;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Log\Events\MessageLogged;
use Klaxon\Laravel\Capture\Breadcrumbs;
use Klaxon\Laravel\Capture\EventBuilder;
use Klaxon\Laravel\Spool\Spool;
use Klaxon\Laravel\Support\Fingerprint;
use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Support\ReleaseDetector;
use Throwable;

/**
 * Jádro knihovny: rozhodne, jestli se zachytává, a zachycenou chybu zapíše do lokální fronty.
 *
 * Nepřekročitelná pravidla (zadání 7.1): nikdy nevyhodit výjimku do aplikace, žádná síť při zachycení,
 * žádná rekurze (chyba knihovny se nezachytává ani neloguje přes Laravel logger).
 */
final class Klaxon
{
    public const SDK_NAME = 'klaxon-laravel';

    public const VERSION = '0.1.0';

    public const LEVELS = [
        'debug' => 100, 'info' => 200, 'notice' => 250, 'warning' => 300,
        'error' => 400, 'critical' => 500, 'alert' => 550, 'emergency' => 600,
    ];

    private bool $capturing = false;

    /** @var array<string, mixed>|null */
    private ?array $job = null;

    private bool $releaseResolved = false;

    private ?string $release = null;

    public function __construct(private readonly Application $app) {}

    /** Je knihovna nastavená: zapnutá, s adresou serveru a klíčem (zadání 7.1, bod 5)? */
    public function configured(): bool
    {
        $config = $this->config();

        return filter_var($config['enabled'] ?? true, FILTER_VALIDATE_BOOL)
            && is_string($config['url'] ?? null) && trim($config['url']) !== ''
            && is_string($config['key'] ?? null) && trim($config['key']) !== '';
    }

    /** Zachytává se? Navíc ne během testů hostitelské aplikace, pokud to konfigurace výslovně nepovolí. */
    public function active(): bool
    {
        if (! $this->configured()) {
            return false;
        }

        return ! $this->app->runningUnitTests() || (bool) ($this->config()['capture_in_tests'] ?? false);
    }

    /** Posluchač MessageLogged: hlášené výjimky (report(), neošetřené) i ruční Log::error(). */
    public function handleLog(MessageLogged $log): void
    {
        if ($this->capturing) {
            return; // rekurze: něco během zachycení zalogovalo
        }

        $this->capturing = true;

        try {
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

            if ($exception !== null && $this->ignored($exception)) {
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
     * Zapíše chybu do lokální fronty – nikdy nesahá na síť.
     *
     * @param  array<mixed>  $context
     */
    public function capture(string $level, string $message, ?Throwable $exception = null, array $context = [], ?string $fingerprint = null): void
    {
        $spool = $this->app->make(Spool::class);
        if ($spool->disabled()) {
            return;
        }

        $builder = $this->app->make(EventBuilder::class);
        $event = $builder->core($level, $message, $exception, $fingerprint);
        $hash = Fingerprint::compute($event);

        // Opakování chyby, kterou tento proces už zapsal: jen přičíst v paměti.
        if ($spool->defer($hash, (string) $event['occurred_at'])) {
            return;
        }

        // Opakování stejné chyby z jiného procesu: přičíst do existujícího souboru, bez skládání celé události.
        $merged = $spool->merge($hash, (string) $event['occurred_at']);
        if ($merged === Spool::MERGED) {
            return;
        }

        $spool->store($hash, $builder->complete($event, $context), $merged === Spool::BUSY);
    }

    public function reaches(string $level): bool
    {
        $minimum = self::LEVELS[strtolower((string) ($this->config()['level'] ?? 'error'))] ?? self::LEVELS['error'];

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

    /** Režimy odesílání, které jsou nastavené (zadání 7.4). @return list<string> */
    public function modes(): array
    {
        $config = $this->config();
        $modes = [];

        if ($config['schedule'] ?? true) {
            $modes[] = 'schedule';
        }

        if (is_string($config['poke_secret'] ?? null) && $config['poke_secret'] !== '') {
            $modes[] = 'poke';
        }

        if ((int) ($config['lottery'] ?? 0) > 0) {
            $modes[] = 'lottery';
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
