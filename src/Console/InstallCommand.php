<?php

namespace Klaxon\Laravel\Console;

use Illuminate\Console\Command;

/**
 * klaxon:install (spec 7.7): publishes the config, adds the variables to .env.example, checks that the fallback
 * directory is writable and, based on the application queue, advises how errors will be sent and how to send the
 * status report.
 */
final class InstallCommand extends Command
{
    protected $signature = 'klaxon:install {--force : Overwrite an already published config/klaxon.php}';

    protected $description = 'Sets up Klaxon in the application: config, .env.example, fallback directory';

    /** Variables added to .env.example. */
    private const VARIABLES = [
        'KLAXON_URL' => '',
        'KLAXON_KEY' => '',
        'KLAXON_QUEUE' => '',
        'KLAXON_POKE_SECRET' => '',
    ];

    public function handle(): int
    {
        $this->call('vendor:publish', ['--tag' => 'klaxon-config', '--force' => (bool) $this->option('force')]);

        $this->updateEnvExample();
        $writable = $this->checkFallback();
        $connection = (string) (config('klaxon.queue.connection') ?: config('queue.default'));
        $driver = (string) config("queue.connections.{$connection}.driver");

        $this->newLine();
        $this->line('Next steps:');
        $this->line('  1. Add KLAXON_URL and KLAXON_KEY to .env (the key is in Klaxon in the project settings).');
        $this->line("  2. Errors go to the application queue (connection {$connection}, driver {$driver}):");
        if (in_array($driver, ['sync', 'null', ''], true)) {
            $this->warn('     the "'.$driver.'" queue does not process jobs - set QUEUE_CONNECTION=database (or KLAXON_QUEUE_CONNECTION).');
        }
        $this->line('     - a worker is running (queue:work): nothing else is needed;');
        $this->line('     - no worker: KLAXON_QUEUE=klaxon and either cron (schedule:run) or poking: KLAXON_POKE_SECRET');
        $this->line('       and in Klaxon the URL '.rtrim((string) config('app.url'), '/').'/'.ltrim((string) config('klaxon.poke_path', '_klaxon/flush'), '/').'.');
        $this->line('  3. php artisan klaxon:test - a test error shows up in the overview.');
        $this->line('  4. php artisan klaxon:report - sends the status report (versions, packages, disk, checks) now;');
        $this->line('     after that it goes out hourly with klaxon:flush or a poke. --dry-run only prints it.');

        return $writable ? self::SUCCESS : self::FAILURE;
    }

    private function updateEnvExample(): void
    {
        $file = $this->laravel->basePath('.env.example');
        if (! is_file($file)) {
            $this->warn('The .env.example file does not exist - add the KLAXON_* variables manually.');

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
            $this->info('.env.example already contains the KLAXON_* variables.');

            return;
        }

        $block = (str_ends_with($content, "\n") || $content === '' ? '' : "\n")."\n# Klaxon - error tracking\n".implode("\n", $missing)."\n";
        file_put_contents($file, $content.$block);
        $this->info('Added to .env.example: '.implode(', ', array_map(fn ($line) => strstr($line, '=', true), $missing)).'.');
    }

    private function checkFallback(): bool
    {
        $path = (string) config('klaxon.fallback.path');

        foreach (['fallback', 'sending'] as $directory) {
            $full = $path.DIRECTORY_SEPARATOR.$directory;
            if (! is_dir($full) && ! @mkdir($full, 0775, true) && ! is_dir($full)) {
                $this->error('The directory '.$full.' cannot be created - Klaxon will not capture errors.');

                return false;
            }
        }

        $probe = $path.DIRECTORY_SEPARATOR.'fallback'.DIRECTORY_SEPARATOR.'.probe-'.bin2hex(random_bytes(4));
        if (@file_put_contents($probe, 'ok') !== 2) {
            $this->error('Cannot write to '.$path.' - Klaxon will not capture errors.');

            return false;
        }

        @unlink($probe);

        // The fallback belongs neither in git nor in the deployed application package.
        $ignore = $path.DIRECTORY_SEPARATOR.'.gitignore';
        if (! is_file($ignore)) {
            @file_put_contents($ignore, "*\n!.gitignore\n");
        }

        $this->info('The fallback directory '.$path.' is writable.');

        return true;
    }
}
