<?php

namespace Klaxon\Laravel\Tests;

use Klaxon\Laravel\KlaxonServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

abstract class TestCase extends Orchestra
{
    protected function getPackageProviders($app): array
    {
        return [KlaxonServiceProvider::class];
    }
}
