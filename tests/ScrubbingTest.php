<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Klaxon\Laravel\Capture\EventBuilder;
use Klaxon\Laravel\Support\Scrubber;
use Klaxon\Laravel\Tests\Concerns\InspectsOutbox;
use RuntimeException;

/**
 * Sensitive data (spec 7.5, protocol ch. 5, acceptance criterion 8): passwords, tokens, cookies and the Authorization
 * header from the test fixture reach neither the queue nor the server. The request body only as field names.
 */
class ScrubbingTest extends TestCase
{
    use InspectsOutbox;

    public function test_nothing_secret_from_the_fixture_reaches_the_queue_or_the_server(): void
    {
        $fixture = json_decode((string) file_get_contents(__DIR__.'/Fixtures/sensitive-request.json'), true);

        // Even if someone added sensitive headers to the sent ones, the filter catches them.
        config()->set('klaxon.request_headers', array_keys($fixture['headers']));
        config()->set('klaxon.scrub_keys', ['iban']);
        // Without surrounding code lines: this test's source itself contains the word "SECRET".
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

        $raw = (string) json_encode($this->queuedEvents(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertCount(2, $this->queuedEvents());
        $this->assertStringNotContainsString('SECRET', $raw);
        $this->assertStringContainsString('[Filtered]', $raw);

        // What may be sent should be sent.
        $event = collect($this->queuedEvents())->firstWhere('message', 'Uložení zakázky selhalo');
        $this->assertSame('Mozilla/5.0 (Klaxon test)', $event['request']['headers']['User-Agent']);
        $this->assertSame('[Filtered]', $event['request']['headers']['Authorization']);
        $this->assertStringContainsString('page=2', $event['request']['url']);
        $this->assertSame(['name', 'email', 'password', 'password_confirmation', '_token', 'card'], $event['request']['body_fields']);

        $logged = collect($this->queuedEvents())->firstWhere('message', 'Platba selhala');
        $this->assertSame(118, $logged['context']['order_id']);
        $this->assertSame(7, $logged['context']['customer']['id']);
        $this->assertSame('[Filtered]', $logged['context']['customer']['iban'], 'A config key is filtered too.');

        // Nor to the server.
        $sent = [];
        Http::fake(function (Request $request) use (&$sent) {
            $sent[] = (string) gzdecode($request->body());

            return Http::response(['accepted' => 2, 'duplicates' => 0, 'rejected' => []], 202);
        });
        $this->runQueuedJobs();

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
