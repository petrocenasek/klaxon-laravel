<?php

namespace Klaxon\Laravel\Tests;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;

/**
 * Registrace balíčku (zadání 7.4, 7.6): výchozí konfigurace (úroveň warning, výchozí fronta aplikace)
 * a klaxon:flush ve scheduleru každou minutu.
 */
class ServiceProviderTest extends TestCase
{
    public function test_config_is_merged_with_defaults(): void
    {
        $this->assertSame('warning', config('klaxon.level'));
        $this->assertNull(config('klaxon.queue.name'), 'Výchozí fronta aplikace – zpracuje ji její worker.');
        $this->assertSame(1000, config('klaxon.fallback.max_files'));
        $this->assertSame(7, config('klaxon.fallback.max_age_days'));
        $this->assertNull(config('klaxon.lottery'), 'Loterie po odpovědi skončila – odesílá fronta.');
        $this->assertFalse(config('klaxon.send_user_pii'));
    }

    public function test_without_a_poke_secret_there_is_no_poke_route(): void
    {
        $this->assertNull(Route::getRoutes()->getByName('klaxon.flush'));
        $this->post('/_klaxon/flush')->assertNotFound();
    }

    public function test_the_package_schedules_the_flush_every_minute(): void
    {
        $events = collect($this->app->make(Schedule::class)->events())
            ->filter(fn ($event) => str_contains((string) $event->command, 'klaxon:flush'));

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events->first()->expression);
    }
}
