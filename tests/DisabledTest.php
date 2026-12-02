<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Support\Facades\Log;
use Klaxon\Laravel\Klaxon;
use Klaxon\Laravel\Tests\Concerns\InspectsOutbox;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/**
 * Main switch (spec 7.1, item 5): KLAXON_ENABLED=false or a missing key or URL = the library does nothing.
 * During the host application's tests nothing is captured by default, so the tests do not fill the queue.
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
            'missing key' => ['no-key'],
            'missing URL' => ['no-url'],
            'host application tests' => ['host-tests'],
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
