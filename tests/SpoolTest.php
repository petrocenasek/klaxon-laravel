<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Support\Facades\Log;
use Klaxon\Laravel\Spool\Spool;
use Klaxon\Laravel\Support\Fingerprint;
use Klaxon\Laravel\Tests\Concerns\InspectsSpool;
use RuntimeException;

/**
 * Lokální fronta a slučování (zadání 7.3, akceptační kritéria 3 a 4): opakování stejné chyby se přičte
 * do jednoho souboru, obsazený zámek se nečeká, fronta nepřekročí strop a přetečení se počítá.
 */
class SpoolTest extends TestCase
{
    use InspectsSpool;

    public function test_ten_thousand_identical_exceptions_end_as_one_file_with_the_exact_count(): void
    {
        for ($i = 0; $i < 10000; $i++) {
            $this->failSaving($i);
        }

        $event = $this->onlyEvent();
        $this->assertSame(10000, $event['count']);
        $this->assertSame([], glob($this->spoolPath.'/spool/.*.tmp') ?: [], 'Nezůstaly dočasné soubory.');
    }

    public function test_a_repeat_moves_the_last_occurrence_and_keeps_the_first(): void
    {
        $this->failSaving(1);
        $first = $this->onlyEvent();

        usleep(5000);
        $this->failSaving(2);

        $merged = $this->onlyEvent();
        $this->assertSame(2, $merged['count']);
        $this->assertSame($first['first_occurred_at'], $merged['first_occurred_at']);
        $this->assertGreaterThan($first['occurred_at'], $merged['occurred_at']);
        $this->assertSame($first['event_id'], $merged['event_id'], 'Sloučená událost si nechá svůj event_id.');
    }

    public function test_the_spool_keeps_itself_out_of_the_host_applications_git(): void
    {
        $this->failSaving(1);

        $this->assertSame("*\n!.gitignore\n", file_get_contents($this->spoolPath.'/.gitignore'));
    }

    public function test_the_file_is_named_by_the_fingerprint(): void
    {
        $this->failSaving(1);

        $this->assertSame(Fingerprint::compute($this->onlyEvent()).'.json', basename($this->spoolFiles()[0]));
    }

    public function test_repeats_in_one_process_are_counted_in_memory_and_written_at_the_end_of_the_request(): void
    {
        $this->failSaving(1);
        $file = glob($this->spoolPath.'/spool/*.json')[0];

        $this->failSaving(2);
        $this->failSaving(3);

        $this->assertSame(1, json_decode((string) file_get_contents($file), true)['count'], 'Opakování zatím jen v paměti.');

        $this->app->terminate();

        $this->assertSame(3, json_decode((string) file_get_contents($file), true)['count']);
    }

    public function test_repeats_counted_in_memory_go_out_as_a_new_event_when_the_file_was_taken_for_sending(): void
    {
        $this->failSaving(1);
        $first = $this->onlyEvent();
        $this->failSaving(2);

        // Flusher (jiný proces) mezitím soubor přesunul do sending/ – opakování č. 2 je zatím jen v paměti.
        $file = glob($this->spoolPath.'/spool/*.json')[0];
        rename($file, $this->spoolPath.'/sending/'.basename($file));
        $this->failSaving(3);

        $event = $this->onlyEvent();
        $this->assertSame(2, $event['count']);
        $this->assertNotSame($first['event_id'], $event['event_id']);
        $this->assertSame($first['message'], $event['message']);
    }

    public function test_a_locked_file_is_not_waited_for_and_a_separate_file_is_written(): void
    {
        $this->failSaving(1);
        $file = $this->spoolFiles()[0];

        // Druhý proces (vlastní instance fronty) narazí na zámek, který drží jiný proces.
        $this->app->forgetInstance(Spool::class);
        $handle = fopen($file, 'r+');
        $this->assertTrue(flock($handle, LOCK_EX));

        $started = microtime(true);
        $this->failSaving(2);
        $elapsed = microtime(true) - $started;

        flock($handle, LOCK_UN);
        fclose($handle);

        $files = $this->spoolFiles();
        $this->assertCount(2, $files);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}-[0-9a-f-]{36}\.json$/', basename($files[0] === $file ? $files[1] : $files[0]));
        $this->assertLessThan(0.5, $elapsed, 'Zachycení na zámek nečekalo.');
        $this->assertSame([1, 1], array_column($this->spoolEvents(), 'count'));
    }

    public function test_the_queue_never_exceeds_the_file_cap_and_counts_what_was_dropped(): void
    {
        config()->set('klaxon.spool.max_files', 3);
        $this->app->forgetInstance(Spool::class);

        foreach (range(1, 5) as $i) {
            Log::error('Jiná chyba '.str_repeat('x', $i));
        }

        $this->assertCount(3, $this->spoolFiles());
        $this->assertSame(2, $this->state()['dropped_total']);

        // Opakování chyby, která už ve frontě je, se přičte i při plné frontě.
        Log::error('Jiná chyba x');
        $this->assertCount(3, $this->spoolFiles());
        $this->assertSame(2, $this->state()['dropped_total']);
    }

    public function test_the_queue_never_exceeds_the_byte_cap(): void
    {
        config()->set('klaxon.spool.max_bytes', 6000);
        $this->app->forgetInstance(Spool::class);

        foreach (range(1, 10) as $i) {
            Log::error('Chyba číslo '.str_repeat('y', $i), ['data' => str_repeat('z', 900)]);
        }

        $bytes = array_sum(array_map('filesize', $this->spoolFiles()));
        $this->assertLessThanOrEqual(6000, $bytes);
        $this->assertGreaterThan(0, $this->state()['dropped_total']);
        $this->assertSame(10, count($this->spoolFiles()) + $this->state()['dropped_total']);
    }

    public function test_a_file_emptied_by_the_flusher_is_not_written_into(): void
    {
        $this->failSaving(1);
        $file = $this->spoolFiles()[0];

        // Flusher soubor vyprázdnil a smazat ho ještě nestihl (Windows, otevřený jinde).
        file_put_contents($file, '');
        $this->failSaving(2);

        $files = $this->spoolFiles();
        $this->assertCount(2, $files);
        $this->assertSame('', file_get_contents($file));
        $other = json_decode((string) file_get_contents($files[0] === $file ? $files[1] : $files[0]), true);
        $this->assertSame(1, $other['count']);
    }

    private function failSaving(int $attempt): void
    {
        // Stejné místo vyhození = stejný otisk, i když se zpráva liší číslem.
        Log::error('Uložení zakázky selhalo', ['exception' => new RuntimeException('Zakázka '.$attempt.' nejde uložit')]);
    }
}
