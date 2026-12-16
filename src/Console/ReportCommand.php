<?php

namespace Klaxon\Laravel\Console;

use Illuminate\Console\Command;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Report\ReportSender;
use Klaxon\Laravel\Support\InternalError;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * klaxon:report (ZADANI-STAV 3): sends the status report now - regardless of the interval or a pause - and prints
 * the server's answer. --dry-run only prints the report as JSON; nothing is sent and the state does not change.
 */
final class ReportCommand extends Command
{
    protected $signature = 'klaxon:report {--dry-run : Print the report as JSON and send nothing}';

    protected $description = 'Sends the application status report to Klaxon now (--dry-run only prints it)';

    /** Seconds for collecting and sending. */
    private const TIME_LIMIT = 30.0;

    public function handle(Klaxon $klaxon, ReportSender $sender): int
    {
        // Nothing logged while collecting or sending is captured as an error (no recursion, spec 7.1).
        $klaxon->sending(true);

        try {
            return $this->option('dry-run') ? $this->dryRun($sender) : $this->send($klaxon, $sender);
        } catch (Throwable $error) {
            InternalError::report($error);
            $this->error('The status report failed: '.get_class($error));

            return self::FAILURE;
        } finally {
            $klaxon->sending(false);
        }
    }

    private function dryRun(ReportSender $sender): int
    {
        $json = (string) json_encode(
            $sender->payload(microtime(true) + self::TIME_LIMIT),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR,
        );

        // Raw: the JSON goes to stdout unchanged (pipe it into jq); remarks go to stderr.
        $this->output->writeln($json, OutputInterface::OUTPUT_RAW);

        if (! $sender->config()->enabled) {
            $this->output->getErrorStyle()->writeln('The status report is disabled (KLAXON_REPORT=false) - it is not sent.');
        }

        return self::SUCCESS;
    }

    private function send(Klaxon $klaxon, ReportSender $sender): int
    {
        if (! $sender->config()->enabled) {
            $this->error('The status report is disabled (KLAXON_REPORT=false). See what it would contain: klaxon:report --dry-run');

            return self::FAILURE;
        }

        if (! $klaxon->configured()) {
            $this->error('Klaxon is not configured: KLAXON_URL or KLAXON_KEY is missing, or KLAXON_ENABLED=false.');

            return self::FAILURE;
        }

        $this->line('Sending the status report to '.rtrim((string) ($klaxon->config()['url'] ?? ''), '/').' ...');
        $result = $sender->send(microtime(true) + self::TIME_LIMIT);

        if ($result->status === 0) {
            $this->error('Server unreachable - '.$result->describe());

            return self::FAILURE;
        }

        $this->line('Response: HTTP '.$result->status);
        if ($result->body !== '') {
            $this->output->writeln($result->body, OutputInterface::OUTPUT_RAW);
        }

        if ($result->successful()) {
            $this->info('Done - the next report goes out in '.$sender->interval().' minutes (with klaxon:flush or a poke).');

            return self::SUCCESS;
        }

        if ($result->status === 404) {
            $this->error('The server does not accept status reports yet (an older Klaxon) - trying again after a full interval.');

            return self::FAILURE;
        }

        $this->error('The server did not accept the report: '.$result->describe());

        return self::FAILURE;
    }
}
