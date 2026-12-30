<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Support\Facades\Log;
use Klaxon\Laravel\Tests\Concerns\InspectsOutbox;
use Monolog\Handler\TestHandler;

/**
 * PHP deprecations (spec 7.2) follow the application's LOG_DEPRECATIONS_CHANNEL: Laravel fires MessageLogged for the
 * ones thrown away in the "null" channel too, those must not reach Klaxon. Ordinary warnings are always sent.
 */
class DeprecationTest extends TestCase
{
    use InspectsOutbox;

    public function test_a_deprecation_thrown_away_by_the_application_is_not_sent(): void
    {
        $this->logDeprecationsTo('null');

        $this->deprecate();

        $this->assertSame([], $this->queuedEvents());
    }

    public function test_a_deprecation_logged_with_its_trace_is_not_sent_either(): void
    {
        $this->logDeprecationsTo('null', trace: true);

        $this->deprecate();

        $this->assertSame([], $this->queuedEvents());
    }

    public function test_an_ordinary_warning_after_a_deprecation_is_sent_without_it_in_the_trail(): void
    {
        config()->set('klaxon.level', 'error');
        $this->logDeprecationsTo('null');

        $this->deprecate();
        Log::warning('Sklad hlásí nízký stav');
        Log::error('Uložení zakázky selhalo');

        $event = $this->onlyEvent();
        $this->assertSame('Uložení zakázky selhalo', $event['message']);
        $this->assertSame(['Sklad hlásí nízký stav'], array_column($event['breadcrumbs'], 'message'));

        config()->set('klaxon.level', 'warning');
        Log::warning('Sklad je prázdný');
        $this->assertSame('Sklad je prázdný', $this->queuedEvents()[1]['message']);
    }

    public function test_a_deprecation_the_application_logs_is_sent(): void
    {
        $this->logDeprecationsTo('stack');

        $this->deprecate();

        $event = $this->onlyEvent();
        $this->assertSame('warning', $event['level']);
        $this->assertStringContainsString('The old() function is deprecated', $event['message']);
    }

    private function logDeprecationsTo(string $channel, bool $trace = false): void
    {
        config()->set('logging.deprecations', ['channel' => $channel, 'trace' => $trace]);
        config()->set('logging.channels.stack', ['driver' => 'monolog', 'handler' => TestHandler::class]);
        config()->set('logging.channels.deprecations', null);
    }

    /** As an outdated package does - through the error handler Laravel registers. */
    private function deprecate(): void
    {
        trigger_error('The old() function is deprecated', E_USER_DEPRECATED);
    }
}
