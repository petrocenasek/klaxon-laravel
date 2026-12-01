<?php

namespace Klaxon\Laravel\Tests;

class ServiceProviderTest extends TestCase
{
    public function test_config_is_merged_with_defaults(): void
    {
        $this->assertTrue(config('klaxon.enabled'));
        $this->assertSame('error', config('klaxon.level'));
        $this->assertSame(storage_path('klaxon'), config('klaxon.spool.path'));
    }
}
