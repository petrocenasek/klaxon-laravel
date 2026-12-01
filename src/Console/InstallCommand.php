<?php

namespace Klaxon\Laravel\Console;

use Illuminate\Console\Command;

/**
 * klaxon:install (zadání 7.7): publikuje konfiguraci, doplní proměnné do .env.example a ověří, že jde
 * zapisovat do adresáře fronty.
 */
final class InstallCommand extends Command
{
    protected $signature = 'klaxon:install {--force : Přepsat už publikovaný config/klaxon.php}';

    protected $description = 'Připraví Klaxon v aplikaci: konfigurace, .env.example, adresář fronty';

    /** Proměnné doplňované do .env.example. */
    private const VARIABLES = [
        'KLAXON_URL' => '',
        'KLAXON_KEY' => '',
        'KLAXON_POKE_SECRET' => '',
    ];

    public function handle(): int
    {
        $this->call('vendor:publish', ['--tag' => 'klaxon-config', '--force' => (bool) $this->option('force')]);

        $this->updateEnvExample();
        $writable = $this->checkSpool();

        $this->newLine();
        $this->line('Další kroky:');
        $this->line('  1. Do .env doplňte KLAXON_URL a KLAXON_KEY (klíč najdete v Klaxonu v nastavení projektu).');
        $this->line('  2. Aplikace bez cronu: nastavte KLAXON_POKE_SECRET a v Klaxonu vyplňte URL pro šťouchání');
        $this->line('     ('.rtrim((string) config('app.url'), '/').'/'.ltrim((string) config('klaxon.poke_path', '_klaxon/flush'), '/').').');
        $this->line('  3. php artisan klaxon:test – testovací chyba se objeví v přehledu.');

        return $writable ? self::SUCCESS : self::FAILURE;
    }

    private function updateEnvExample(): void
    {
        $file = $this->laravel->basePath('.env.example');
        if (! is_file($file)) {
            $this->warn('Soubor .env.example neexistuje – proměnné KLAXON_* doplňte ručně.');

            return;
        }

        $content = (string) file_get_contents($file);
        $missing = [];
        foreach (self::VARIABLES as $name => $value) {
            if (preg_match('/^'.preg_quote($name, '/').'=/m', $content) !== 1) {
                $missing[] = $name.'='.$value;
            }
        }

        if ($missing === []) {
            $this->info('.env.example už proměnné KLAXON_* obsahuje.');

            return;
        }

        $block = (str_ends_with($content, "\n") || $content === '' ? '' : "\n")."\n# Klaxon – sběr chyb\n".implode("\n", $missing)."\n";
        file_put_contents($file, $content.$block);
        $this->info('Do .env.example doplněno: '.implode(', ', array_map(fn ($line) => strstr($line, '=', true), $missing)).'.');
    }

    private function checkSpool(): bool
    {
        $path = (string) config('klaxon.spool.path');

        foreach (['spool', 'sending'] as $directory) {
            $full = $path.DIRECTORY_SEPARATOR.$directory;
            if (! is_dir($full) && ! @mkdir($full, 0775, true) && ! is_dir($full)) {
                $this->error('Adresář '.$full.' nejde vytvořit – Klaxon nebude chyby zachytávat.');

                return false;
            }
        }

        $probe = $path.DIRECTORY_SEPARATOR.'spool'.DIRECTORY_SEPARATOR.'.probe-'.bin2hex(random_bytes(4));
        if (@file_put_contents($probe, 'ok') !== 2) {
            $this->error('Do '.$path.' nejde zapisovat – Klaxon nebude chyby zachytávat.');

            return false;
        }

        @unlink($probe);

        // Fronta nepatří do gitu ani do nasazovaného balíku aplikace.
        $ignore = $path.DIRECTORY_SEPARATOR.'.gitignore';
        if (! is_file($ignore)) {
            @file_put_contents($ignore, "*\n!.gitignore\n");
        }

        $this->info('Adresář fronty '.$path.' je zapisovatelný.');

        return true;
    }
}
