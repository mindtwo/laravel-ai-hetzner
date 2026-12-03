<?php

namespace Mindtwo\LaravelAiHetzner\Tests;

use Laravel\Ai\AiServiceProvider;
use Mindtwo\LaravelAiHetzner\Facades\Hetzner;
use Mindtwo\LaravelAiHetzner\HetznerServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Prism\Prism\PrismServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        Hetzner::purge();
    }

    protected function getPackageProviders($app): array
    {
        return [
            PrismServiceProvider::class,
            AiServiceProvider::class,
            HetznerServiceProvider::class,
        ];
    }
}
