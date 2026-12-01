<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Klaxon\Laravel\Spool\Spool;
use Klaxon\Laravel\Tests\Concerns\InspectsSpool;
use Klaxon\Laravel\Transport\Flusher;
use RuntimeException;

/**
 * Nepřekročitelná pravidla (zadání 7.1, akceptační kritéria 1 a 2): knihovna nikdy nevyhodí výjimku do aplikace,
 * při zachycení nesahá na síť, nezacyklí se a nezapisovatelný adresář aplikaci nijak nezmění; v logu nejvýš 1 řádek.
 */
class NeverThrowsTest extends TestCase
{
    use InspectsSpool;

    public function test_an_unwritable_queue_directory_silently_disables_capture_with_one_log_line(): void
    {
        // Cesta vede „skrz“ obyčejný soubor – adresář nejde vytvořit na žádném systému.
        $blocker = dirname($this->spoolPath).DIRECTORY_SEPARATOR.'soubor';
        @mkdir(dirname($blocker), 0775, true);
        file_put_contents($blocker, 'x');
        config()->set('klaxon.spool.path', $blocker.DIRECTORY_SEPARATOR.'klaxon');
        $this->app->forgetInstance(Spool::class);

        for ($i = 0; $i < 20; $i++) {
            report(new RuntimeException('Chyba '.$i));
            Log::error('Ruční chyba '.$i);
        }

        $this->assertCount(1, $this->internalErrors, 'Za proces nejvýš jeden řádek do error_log().');
        $this->assertStringStartsWith('[klaxon] zachytávání vypnuto', $this->internalErrors[0]);
    }

    public function test_capture_never_touches_the_network_even_when_the_server_is_down(): void
    {
        Http::preventStrayRequests();
        Http::fake(fn () => throw new ConnectionException('Connection refused'));

        $durations = [];
        for ($i = 0; $i < 200; $i++) {
            $started = hrtime(true);
            report(new RuntimeException('Chyba '.$i.' '.str_repeat('x', $i % 7)));
            $durations[] = (hrtime(true) - $started) / 1e6;
        }

        Http::assertNothingSent();
        sort($durations);
        // Zadání: zachycení p99 < 10 ms. V testu s rezervou na pomalý disk CI.
        $this->assertLessThan(25, $durations[(int) floor(count($durations) * 0.99) - 1], 'p99 zachycení v ms');
    }

    public function test_a_flush_against_a_dead_server_does_not_throw(): void
    {
        Http::fake(fn () => throw new ConnectionException('Connection refused'));
        report(new RuntimeException('Zakázka nejde uložit'));

        $result = $this->app->make(Flusher::class)->flush(5, 'schedule');

        $this->assertSame('backoff', $result['status']);
        $this->assertCount(1, $this->spoolFiles(), 'Událost zůstala ve frontě na později.');
    }

    public function test_logging_during_capture_does_not_recurse(): void
    {
        $nested = new class implements Arrayable
        {
            public int $calls = 0;

            public function toArray(): array
            {
                $this->calls++;
                Log::error('Chyba uvnitř zachycení');

                return ['ok' => true];
            }
        };

        Log::error('Vnější chyba', ['data' => $nested]);

        $this->assertSame(1, $nested->calls);
        $this->assertSame('Vnější chyba', $this->onlyEvent()['message']);
    }

    public function test_a_context_value_that_cannot_be_converted_does_not_break_capture(): void
    {
        $broken = new class implements \JsonSerializable
        {
            public function jsonSerialize(): mixed
            {
                throw new RuntimeException('Nejde serializovat');
            }
        };
        $resource = fopen('php://memory', 'r');

        // Přímo událostí – Monolog hostitelské aplikace by na takovém kontextu spadl sám, ještě před knihovnou.
        event(new MessageLogged('error', 'Kontext s potížemi', ['broken' => $broken, 'stream' => $resource, 'inf' => INF]));

        $context = $this->onlyEvent()['context'];
        $this->assertStringContainsString('@anonymous', $context['broken']);
        $this->assertSame('[resource stream]', $context['stream']);
        $this->assertSame('INF', $context['inf']);
        $this->assertSame([], $this->internalErrors);
    }
}
