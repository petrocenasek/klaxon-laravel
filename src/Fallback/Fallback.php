<?php

namespace Klaxon\Laravel\Fallback;

use Klaxon\Laravel\Support\InternalError;
use Klaxon\Laravel\Support\StateStore;
use Throwable;

/**
 * Záložní soubor (zadání 7.3): když událost nejde vložit do fronty aplikace (nedostupná databáze nebo Redis,
 * fronta „sync“), zapíše se dávka do storage/klaxon/fallback/{čas}-{počet}-{id}.json. Odešle ji příští zpracování
 * fronty Klaxonu, scheduler (klaxon:flush) nebo šťouchnutí. Strop počtu souborů a bajtů; nad ním se zahazuje a počítá.
 * Nezapisovatelný adresář nebo plný disk = tiché vypnutí zálohy pro daný proces (jeden řádek do error_log).
 */
final class Fallback
{
    private bool $disabled = false;

    private ?int $bytes = null;

    public function __construct(
        private readonly string $path,
        private readonly StateStore $state,
        private readonly int $maxFiles = 1000,
        private readonly int $maxBytes = 20 * 1024 * 1024,
    ) {}

    public function path(string $relative = ''): string
    {
        return rtrim($this->path, '/\\').($relative !== '' ? DIRECTORY_SEPARATOR.$relative : '');
    }

    /** @param  list<array<string, mixed>>  $events */
    public function store(array $events): bool
    {
        if ($events === []) {
            return true;
        }

        try {
            if ($this->disabled || ! $this->ensureDirectories()) {
                $this->drop(count($events));

                return false;
            }

            $content = (string) json_encode($events, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            if (count($this->files('fallback')) + count($this->files('sending')) >= $this->maxFiles
                || $this->usedBytes() + strlen($content) > $this->maxBytes) {
                $this->drop(count($events));

                return false;
            }

            $name = sprintf('%s-%d-%s.json', number_format(microtime(true), 6, '', ''), count($events), bin2hex(random_bytes(6)));
            $target = $this->path('fallback'.DIRECTORY_SEPARATOR.$name);
            $temporary = $target.'.tmp';
            if (@file_put_contents($temporary, $content, LOCK_EX) === false || ! @rename($temporary, $target)) {
                @unlink($temporary);
                $this->disable('zápis do '.$this->path('fallback').' selhal');
                $this->drop(count($events));

                return false;
            }
            $this->bytes = $this->usedBytes() + strlen($content);

            return true;
        } catch (Throwable $error) {
            InternalError::report($error);

            return false;
        }
    }

    /** Počet událostí čekajících v záloze (podle názvů souborů, bez čtení obsahu). */
    public function pendingCount(): int
    {
        $count = 0;
        foreach ([...$this->files('fallback'), ...$this->files('sending')] as $file) {
            $count += (int) (explode('-', basename($file))[1] ?? 1);
        }

        return $count;
    }

    /**
     * Vezme nejstarší soubory k odeslání (přesune je do sending/). Události starší než $maxAgeDays zahodí.
     *
     * @return array<string, list<array<string, mixed>>> cesta v sending/ => události
     */
    public function claim(int $maxEvents, int $maxAgeDays = 7): array
    {
        $claimed = [];
        $taken = 0;
        $cutoff = time() - $maxAgeDays * 86400;

        foreach ($this->files('fallback') as $file) {
            if ($taken >= $maxEvents) {
                break;
            }

            $target = $this->path('sending'.DIRECTORY_SEPARATOR.basename($file));
            if (! @rename($file, $target)) {
                continue; // vzal ho souběžný proces
            }

            $events = json_decode((string) @file_get_contents($target), true);
            $events = is_array($events) ? array_values(array_filter($events, 'is_array')) : [];
            $fresh = array_values(array_filter($events, fn (array $event) => strtotime((string) ($event['occurred_at'] ?? '')) >= $cutoff));
            if (count($fresh) < count($events)) {
                $this->drop(count($events) - count($fresh));
            }

            if ($fresh === []) {
                @unlink($target);

                continue;
            }

            $claimed[$target] = $fresh;
            $taken += count($fresh);
        }
        $this->bytes = null;

        return $claimed;
    }

    /** @param  iterable<string>  $files */
    public function delete(iterable $files): void
    {
        foreach ($files as $file) {
            @unlink($file);
        }
        $this->bytes = null;
    }

    /** Vrátí soubory ze sending/ zpět do zálohy (odeslání se nepovedlo). @param  iterable<string>  $files */
    public function release(iterable $files): void
    {
        foreach ($files as $file) {
            @rename($file, $this->path('fallback'.DIRECTORY_SEPARATOR.basename($file)));
        }
    }

    /** Soubory zaseknuté v sending/ (spadlý proces) vrátí do zálohy; duplicity ohlídá event_id na serveru. */
    public function recoverStuck(int $olderThanSeconds = 600): int
    {
        $recovered = 0;
        foreach ($this->files('sending') as $file) {
            if ((int) @filemtime($file) < time() - $olderThanSeconds) {
                $this->release([$file]);
                $recovered++;
            }
        }

        return $recovered;
    }

    /** @return list<string> nejstarší první */
    public function files(string $directory): array
    {
        $files = glob($this->path($directory).DIRECTORY_SEPARATOR.'*.json') ?: [];
        sort($files);

        return $files;
    }

    private function usedBytes(): int
    {
        if ($this->bytes === null) {
            $this->bytes = 0;
            foreach ([...$this->files('fallback'), ...$this->files('sending')] as $file) {
                $this->bytes += (int) @filesize($file);
            }
        }

        return $this->bytes;
    }

    private function drop(int $count): void
    {
        $this->state->increment('dropped_total', $count);
    }

    private function ensureDirectories(): bool
    {
        foreach (['fallback', 'sending'] as $directory) {
            $path = $this->path($directory);
            if (! is_dir($path) && ! @mkdir($path, 0775, true) && ! is_dir($path)) {
                $this->disable('nelze vytvořit '.$path);

                return false;
            }
        }

        // Záloha nesmí skončit v gitu hostitelské aplikace.
        $ignore = $this->path('.gitignore');
        if (! is_file($ignore)) {
            @file_put_contents($ignore, "*\n!.gitignore\n");
        }

        return true;
    }

    private function disable(string $reason): void
    {
        $this->disabled = true;
        InternalError::report(new \RuntimeException('Záloha Klaxonu vypnuta: '.$reason));
    }
}
