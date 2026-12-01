<?php

namespace Klaxon\Laravel\Spool;

use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Support\Text;
use Klaxon\Laravel\Support\Uuid7;
use Throwable;

/**
 * Lokální fronta na disku (zadání 7.3): storage/klaxon/spool/{otisk}.json, sending/, state.json.
 *
 * - Nová chyba se zapíše do dočasného souboru a atomicky (bez přepsání) přesune na místo.
 * - Opakování stejné chyby se přičte do existujícího souboru pod zámkem LOCK_EX|LOCK_NB; když zámek nejde
 *   získat hned, nečeká se a vznikne samostatný soubor {otisk}-{uuid}.json.
 * - Strop počtu souborů a bajtů; nad ním se zahazuje a počítá do state.json.
 * - Nezapisovatelný adresář nebo plný disk = tiché vypnutí zachycení pro daný proces.
 */
final class Spool
{
    public const MERGED = 'merged';

    public const MISSING = 'missing';

    public const BUSY = 'busy';

    private const MAX_COUNT = 1_000_000;

    private bool $disabled = false;

    private bool $directoriesReady = false;

    /** @var array{files: int, bytes: int}|null */
    private ?array $usage = null;

    private float $usageMeasuredAt = 0.0;

    public function __construct(
        private readonly string $path,
        private readonly int $maxFiles,
        private readonly int $maxBytes,
        private readonly StateStore $state,
    ) {}

    public function path(string $relative = ''): string
    {
        return rtrim($this->path, '/\\').($relative === '' ? '' : DIRECTORY_SEPARATOR.$relative);
    }

    public function disabled(): bool
    {
        return $this->disabled;
    }

    /**
     * Přičte opakování do existujícího souboru {otisk}.json.
     *
     * @return self::MERGED|self::MISSING|self::BUSY
     */
    public function merge(string $fingerprint, string $occurredAt, int $count = 1): string
    {
        $file = $this->path('spool'.DIRECTORY_SEPARATOR.$fingerprint.'.json');
        if (! is_file($file)) {
            return self::MISSING;
        }

        $handle = @fopen($file, 'r+');
        if ($handle === false) {
            return self::MISSING;
        }

        try {
            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                return self::BUSY;
            }

            try {
                $event = json_decode((string) stream_get_contents($handle), true);

                // Prázdný soubor právě vyprázdnil flusher (přesunul ho k odeslání) – do něj už nepsat.
                if (! is_array($event) || (int) ($event['count'] ?? 1) + $count > self::MAX_COUNT) {
                    return self::BUSY;
                }

                $event['count'] = (int) ($event['count'] ?? 1) + $count;
                if (strcmp($occurredAt, (string) ($event['occurred_at'] ?? '')) > 0) {
                    $event['occurred_at'] = $occurredAt;
                }

                $json = $this->encode($event);
                ftruncate($handle, 0);
                rewind($handle);
                if (fwrite($handle, $json) !== strlen($json)) {
                    $this->disable('zápis do fronty selhal (plný disk?)');

                    return self::BUSY;
                }
                fflush($handle);

                return self::MERGED;
            } finally {
                flock($handle, LOCK_UN);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Uloží novou událost. $separate = soubor {otisk}-{uuid}.json (zámek byl obsazený).
     *
     * @param  array<string, mixed>  $event
     */
    public function store(string $fingerprint, array $event, bool $separate = false): bool
    {
        if ($this->disabled || ! $this->ensureDirectories()) {
            return false;
        }

        $json = $this->encode($event);

        if (! $this->hasRoomFor(strlen($json))) {
            $this->state->increment('dropped_total');

            return false;
        }

        $directory = $this->path('spool');
        $temporary = $directory.DIRECTORY_SEPARATOR.'.'.$fingerprint.'.'.bin2hex(random_bytes(4)).'.tmp';

        if (@file_put_contents($temporary, $json) !== strlen($json)) {
            @unlink($temporary);
            $this->disable('zápis do fronty selhal (plný disk?)');

            return false;
        }

        $target = $directory.DIRECTORY_SEPARATOR.$fingerprint.($separate ? '-'.Uuid7::generate() : '').'.json';

        if (! $separate) {
            // link() selže, když cíl už existuje – nikdy tak nepřepíšeme soubor, do kterého mezitím někdo přičetl.
            if (@link($temporary, $target)) {
                @unlink($temporary);
                $this->account(strlen($json));

                return true;
            }

            if (is_file($target)) {
                if ($this->merge($fingerprint, (string) $event['occurred_at'], (int) ($event['count'] ?? 1)) === self::MERGED) {
                    @unlink($temporary);

                    return true;
                }

                $target = $directory.DIRECTORY_SEPARATOR.$fingerprint.'-'.Uuid7::generate().'.json';
            }
        }

        if (! @rename($temporary, $target)) {
            @unlink($temporary);
            $this->disable('přesun souboru ve frontě selhal');

            return false;
        }

        $this->account(strlen($json));

        return true;
    }

    /** Počet událostí čekajících na odeslání (spool i sending). */
    public function pendingCount(): int
    {
        return count($this->files('spool')) + count($this->files('sending'));
    }

    /** Levná kontrola, jestli fronta není prázdná (pro loterii). */
    public function hasPending(): bool
    {
        $handle = @opendir($this->path('spool'));
        if ($handle === false) {
            return false;
        }

        try {
            while (($entry = readdir($handle)) !== false) {
                if (str_ends_with($entry, '.json')) {
                    return true;
                }
            }
        } finally {
            closedir($handle);
        }

        return false;
    }

    /**
     * Vezme nejstarší soubory z fronty a přesune je do sending/. Poškozené a příliš staré zahodí.
     *
     * @return array{files: array<string, array<string, mixed>>, dropped: int}
     */
    public function claim(int $maxEvents, int $maxBytes, int $maxAgeDays): array
    {
        $claimed = [];
        $dropped = 0;
        $bytes = 0;
        $oldest = time() - $maxAgeDays * 86400;

        if (! $this->ensureDirectories()) {
            return ['files' => [], 'dropped' => 0];
        }

        foreach ($this->files('spool', sortByAge: true) as $file) {
            if (count($claimed) >= $maxEvents) {
                break;
            }

            $handle = @fopen($file, 'r+');
            if ($handle === false) {
                continue;
            }

            if (! flock($handle, LOCK_EX | LOCK_NB)) {
                fclose($handle);

                continue;
            }

            $content = (string) stream_get_contents($handle);
            $event = json_decode($content, true);
            $occurred = is_array($event) ? Text::parseTime($event['occurred_at'] ?? null) : null;

            if (! is_array($event) || $occurred === null || $occurred < $oldest) {
                // Prázdný soubor je zbytek po předchozím přesunu; poškozený nebo starý se zahodí a započítá.
                $this->dispose($handle, $file);
                if ($content !== '') {
                    $dropped++;
                }

                continue;
            }

            if ($claimed !== [] && $bytes + strlen($content) > $maxBytes) {
                flock($handle, LOCK_UN);
                fclose($handle);
                break;
            }

            $target = $this->uniqueTarget('sending', basename($file));
            if (! $this->writeAtomically($target, $content)) {
                flock($handle, LOCK_UN);
                fclose($handle);
                break;
            }

            $this->dispose($handle, $file);
            $claimed[$target] = $event;
            $bytes += strlen($content);
        }

        if ($dropped > 0) {
            $this->state->increment('dropped_total', $dropped);
        }

        $this->usage = null;

        return ['files' => $claimed, 'dropped' => $dropped];
    }

    /** @param  iterable<string>  $files  soubory v sending/ – odeslané nebo zahozené */
    public function delete(iterable $files): void
    {
        foreach ($files as $file) {
            @unlink($file);
        }

        $this->usage = null;
    }

    /** @param  iterable<string>  $files  soubory v sending/, které se vrací do fronty k dalšímu pokusu */
    public function release(iterable $files): void
    {
        foreach ($files as $file) {
            if (is_file($file)) {
                @rename($file, $this->uniqueTarget('spool', basename($file)));
            }
        }
    }

    /** Vrátí do fronty soubory zaseknuté v sending/ (proces spadl uprostřed odesílání) a uklidí staré dočasné soubory. */
    public function recoverStuck(int $olderThanSeconds = 600): int
    {
        $limit = time() - $olderThanSeconds;
        $recovered = 0;

        foreach ($this->files('sending') as $file) {
            if ((int) @filemtime($file) < $limit) {
                $this->release([$file]);
                $recovered++;
            }
        }

        foreach (['spool', 'sending'] as $directory) {
            foreach (glob($this->path($directory).DIRECTORY_SEPARATOR.'.*.tmp') ?: [] as $file) {
                if ((int) @filemtime($file) < $limit) {
                    @unlink($file);
                }
            }
        }

        return $recovered;
    }

    /** @return list<string> */
    public function files(string $directory, bool $sortByAge = false): array
    {
        $files = glob($this->path($directory).DIRECTORY_SEPARATOR.'*.json') ?: [];

        if ($sortByAge) {
            $times = [];
            foreach ($files as $file) {
                $times[$file] = (int) @filemtime($file);
            }
            asort($times);
            $files = array_keys($times);
        }

        return array_values($files);
    }

    private function hasRoomFor(int $bytes): bool
    {
        // Obsah adresáře se přepočítá nejvýš jednou za sekundu, mezitím se jen přičítá, co zapsal tento proces.
        if ($this->usage === null || microtime(true) - $this->usageMeasuredAt > 1.0) {
            $files = 0;
            $size = 0;
            foreach (['spool', 'sending'] as $directory) {
                foreach ($this->files($directory) as $file) {
                    $files++;
                    $size += (int) @filesize($file);
                }
            }
            $this->usage = ['files' => $files, 'bytes' => $size];
            $this->usageMeasuredAt = microtime(true);
        }

        return $this->usage['files'] + 1 <= $this->maxFiles && $this->usage['bytes'] + $bytes <= $this->maxBytes;
    }

    private function account(int $bytes): void
    {
        if ($this->usage !== null) {
            $this->usage['files']++;
            $this->usage['bytes'] += $bytes;
        }
    }

    private function ensureDirectories(): bool
    {
        if ($this->directoriesReady) {
            return true;
        }

        foreach (['spool', 'sending'] as $directory) {
            $path = $this->path($directory);
            if (! is_dir($path) && ! @mkdir($path, 0775, true) && ! is_dir($path)) {
                $this->disable('adresář fronty '.$path.' nejde vytvořit');

                return false;
            }

            if (! is_writable($path)) {
                $this->disable('adresář fronty '.$path.' není zapisovatelný');

                return false;
            }
        }

        return $this->directoriesReady = true;
    }

    private function uniqueTarget(string $directory, string $name): string
    {
        $target = $this->path($directory).DIRECTORY_SEPARATOR.$name;
        if (! file_exists($target)) {
            return $target;
        }

        $fingerprint = explode('-', basename($name, '.json'), 2)[0];

        return $this->path($directory).DIRECTORY_SEPARATOR.$fingerprint.'-'.Uuid7::generate().'.json';
    }

    private function writeAtomically(string $target, string $content): bool
    {
        $temporary = dirname($target).DIRECTORY_SEPARATOR.'.'.basename($target).'.'.bin2hex(random_bytes(4)).'.tmp';
        if (@file_put_contents($temporary, $content) !== strlen($content) || ! @rename($temporary, $target)) {
            @unlink($temporary);

            return false;
        }

        return true;
    }

    /**
     * Vyprázdní a smaže soubor, který držíme pod zámkem. Vyprázdnění zajistí, že proces, který soubor otevřel
     * před smazáním a čeká na zámek, do něj nic nepřičte (uvidí prázdný soubor a zapíše si vlastní).
     *
     * @param  resource  $handle
     */
    private function dispose($handle, string $file): void
    {
        ftruncate($handle, 0);
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);
        @unlink($file);
    }

    /** @param  array<string, mixed>  $event */
    private function encode(array $event): string
    {
        return (string) json_encode(
            $event,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );
    }

    private function disable(string $reason): void
    {
        $this->disabled = true;

        try {
            InternalError::report('zachytávání vypnuto pro tento proces: '.$reason);
        } catch (Throwable) {
            // nic
        }
    }
}
