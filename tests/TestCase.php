<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests;

use Gulf\Payments\PaymentsServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;

/**
 * Base test case: boots a minimal Testbench app with the package provider and
 * an in-memory sqlite database, and runs the package migrations for each test.
 *
 * NOTE: the Testbench hook methods below are declared with UNTYPED $app to stay
 * signature-compatible with Orchestra\Testbench\TestCase (its overrides are
 * untyped); adding an Application type hint or a `void` return violates LSP and
 * fatals at boot.
 */
abstract class TestCase extends Orchestra
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
    }

    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            PaymentsServiceProvider::class,
        ];
    }

    protected function defineEnvironment($app)
    {
        $config = $app->make('config');

        $config->set('database.default', 'testing');
        $config->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]);
    }
}
