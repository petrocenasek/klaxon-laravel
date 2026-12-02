<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Support\Facades\Log;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Tests\Concerns\InspectsOutbox;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Vypínač (zadání 7.1, bod 5): KLAXON_ENABLED=false nebo chybějící klíč či URL = knihovna nedělá nic.
 * Během testů hostitelské aplikace se ve výchozím stavu nezachytává, aby testy neplnily frontu.
 */
class DisabledTest extends TestCase
{
    use InspectsOutbox;

    private string $case = '';

    /** @return array<string, array{string}> */
    public static function switches(): array
    {
        return [
            'KLAXON_ENABLED=false' => ['disabled'],
            'chybí klíč' => ['no-key'],
            'chybí URL' => ['no-url'],
            'testy hostitelské aplikace' => ['host-tests'],
        ];
    }

    #[DataProvider('switches')]
    public function test_the_library_does_nothing_when_switched_off(string $case): void
    {
        $this->assertFalse($this->app->make(Klaxon::class)->active());

        report(new RuntimeException('Zakázka nejde uložit'));
        Log::error('Ruční chyba');

        $this->assertSame([], $this->queuedJobs());
        $this->assertDirectoryDoesNotExist($this->fallbackPath);
    }

    protected function setUp(): void
    {
        $this->case = (string) ($this->providedData()[0] ?? '');

        parent::setUp();
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        match ($this->case) {
            'disabled' => $app['config']->set('klaxon.enabled', false),
            'no-key' => $app['config']->set('klaxon.key', null),
            'no-url' => $app['config']->set('klaxon.url', ''),
            'host-tests' => $app['config']->set('klaxon.capture_in_tests', false),
            default => null,
        };
    }
}
