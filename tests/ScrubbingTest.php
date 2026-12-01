<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Klaxon\Laravel\Capture\EventBuilder;
use Klaxon\Laravel\Support\Scrubber;
use Klaxon\Laravel\Tests\Concerns\InspectsSpool;
use Klaxon\Laravel\Transport\Flusher;
use RuntimeException;

/**
 * Citlivá data (zadání 7.5, protokol kap. 5, akceptační kritérium 8): hesla, tokeny, cookies a hlavička
 * Authorization z testovací fixtury se nedostanou do fronty ani na server. Tělo požadavku jen jako názvy polí.
 */
class ScrubbingTest extends TestCase
{
    use InspectsSpool;

    public function test_nothing_secret_from_the_fixture_reaches_the_queue_or_the_server(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/Fixtures/sensitive-request.json'), true);

        // I kdyby si někdo citlivé hlavičky přidal do posílaných, filtr je zachytí.
        config()->set('klaxon.request_headers', array_keys($fixture['headers']));
        config()->set('klaxon.scrub_keys', ['iban']);
        // Bez okolních řádků kódu: zdroják tohoto testu sám obsahuje slovo „SECRET“.
        config()->set('klaxon.limits.context_frames', 0);
        $this->app->forgetInstance(Scrubber::class);
        $this->app->forgetInstance(EventBuilder::class);

        Route::post('/orders', function () use ($fixture) {
            Log::error('Platba selhala', $fixture['context']);

            throw new RuntimeException('Uložení zakázky selhalo');
        })->name('orders.store');

        $server = [];
        foreach ($fixture['headers'] as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        $this->call('POST', '/orders?'.http_build_query($fixture['query']), $fixture['body'], [], [], $server);

        $raw = implode("\n", array_map('file_get_contents', $this->spoolFiles()));
        $this->assertCount(2, $this->spoolFiles());
        $this->assertStringNotContainsString('SECRET', $raw);
        $this->assertStringContainsString('[Filtered]', $raw);

        // Co se smí poslat, poslat se má.
        $event = collect($this->spoolEvents())->firstWhere('message', 'Uložení zakázky selhalo');
        $this->assertSame('Mozilla/5.0 (Klaxon test)', $event['request']['headers']['User-Agent']);
        $this->assertSame('[Filtered]', $event['request']['headers']['Authorization']);
        $this->assertStringContainsString('page=2', $event['request']['url']);
        $this->assertSame(['name', 'email', 'password', 'password_confirmation', '_token', 'card'], $event['request']['body_fields']);

        $logged = collect($this->spoolEvents())->firstWhere('message', 'Platba selhala');
        $this->assertSame(118, $logged['context']['order_id']);
        $this->assertSame(7, $logged['context']['customer']['id']);
        $this->assertSame('[Filtered]', $logged['context']['customer']['iban'], 'Klíč z konfigurace se filtruje taky.');

        // Ani na server.
        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $sent[] = (string) gzdecode($request->body());

            return Http::response(['accepted' => 2, 'duplicates' => 0, 'rejected' => []], 202);
        });
        $this->app->make(Flusher::class)->flush(5, 'schedule');

        $this->assertNotEmpty($sent);
        $this->assertStringNotContainsString('SECRET', implode("\n", $sent));
    }

    public function test_the_filter_ignores_letter_case_and_depth(): void
    {
        $scrubber = new Scrubber(['Rodne_Cislo']);

        $this->assertSame(
            ['a' => ['b' => ['PASSWORD' => '[Filtered]', 'x' => 1]], 'rodne_cislo' => '[Filtered]', 'Set-Cookie' => '[Filtered]'],
            $scrubber->scrub(['a' => ['b' => ['PASSWORD' => 'tajne', 'x' => 1]], 'rodne_cislo' => '123', 'Set-Cookie' => 'c=1']),
        );
    }

    public function test_query_string_values_are_filtered_and_the_rest_of_the_url_is_kept(): void
    {
        $scrubber = new Scrubber;

        $this->assertSame(
            'https://vnt.example.cz/orders?page=2&token=[Filtered]&user%5Bpassword%5D=[Filtered]#detail',
            $scrubber->scrubUrl('https://vnt.example.cz/orders?page=2&token=abc&user%5Bpassword%5D=xyz#detail'),
        );
    }

    public function test_console_option_values_with_a_sensitive_name_are_filtered(): void
    {
        $this->assertSame(
            ['--password=[Filtered]', '--token', '[Filtered]', '--force', '12'],
            (new Scrubber)->scrubArguments(['--password=tajne', '--token', 'abc', '--force', '12']),
        );
    }
}
