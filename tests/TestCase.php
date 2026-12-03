<?php

namespace mindtwo\LaravelAiSpark\Tests;

use Laravel\Ai\AiServiceProvider;
use mindtwo\LaravelAiSpark\Facades\Spark;
use mindtwo\LaravelAiSpark\SparkServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use Prism\Prism\PrismServiceProvider;

abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        Spark::purge();
    }

    protected function getPackageProviders($app): array
    {
        return [
            PrismServiceProvider::class,
            AiServiceProvider::class,
            SparkServiceProvider::class,
        ];
    }
}
