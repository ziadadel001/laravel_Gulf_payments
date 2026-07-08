<?php

declare(strict_types=1);

use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\Schema;

/**
 * SchemaFeatures is the Wave-2 gate: enabled($module) is true only when the
 * config flag is exactly true AND the backing table exists. The flag is checked
 * FIRST and short-circuits with NO database access.
 */

/**
 * A connection resolver spy that records how many times connection() is asked
 * for — used to prove the flag-off path never touches the database.
 */
function recordingResolver(): ConnectionResolverInterface
{
    return new class implements ConnectionResolverInterface
    {
        public int $calls = 0;

        public function connection($name = null)
        {
            $this->calls++;

            throw new RuntimeException('connection() must not be called when the flag is off');
        }

        public function getDefaultConnection()
        {
            return 'testing';
        }

        public function setDefaultConnection($name)
        {
            // no-op
        }
    };
}

it('returns false and makes NO database hit when the module flag is off', function (): void {
    /** @var ConfigRepository $config */
    $config = app(ConfigRepository::class);
    $config->set('payments.schema.customers', false);

    $resolver = recordingResolver();
    $features = new SchemaFeatures($config, $resolver);

    expect($features->enabled('customers'))->toBeFalse()
        ->and($resolver->calls)->toBe(0);
});

it('treats a falsy/unrecognized flag as off without a database hit', function (): void {
    /** @var ConfigRepository $config */
    $config = app(ConfigRepository::class);
    // A falsy/unrecognized value must NOT enable the module — and must short-circuit
    // before touching the database.
    $config->set('payments.schema.vault', 'off');

    $resolver = recordingResolver();
    $features = new SchemaFeatures($config, $resolver);

    expect($features->enabled('vault'))->toBeFalse()
        ->and($resolver->calls)->toBe(0);
});

it('coerces a truthy env-style flag value to on', function (): void {
    /** @var ConfigRepository $config */
    $config = app(ConfigRepository::class);
    // Env values like "1"/"true"/"on" must enable the module (never silently off).
    $config->set('payments.schema.customers', '1');

    Schema::create('payment_customers', function ($table): void {
        $table->id();
    });

    $features = new SchemaFeatures($config, app('db'));

    // '1' is honored as ON, so with the table present enabled() is true.
    expect($features->enabled('customers'))->toBeTrue();
});

it('returns false when the flag is on but the table is missing', function (): void {
    /** @var ConfigRepository $config */
    $config = app(ConfigRepository::class);
    $config->set('payments.schema.customers', true);

    // Real connection resolver (in-memory sqlite); payment_customers never created.
    $features = new SchemaFeatures($config, app('db'));

    expect($features->enabled('customers'))->toBeFalse();
});

it('returns true only when the flag is on AND the table exists', function (): void {
    /** @var ConfigRepository $config */
    $config = app(ConfigRepository::class);
    $config->set('payments.schema.customers', true);

    Schema::create('payment_customers', function ($table): void {
        $table->id();
    });

    $features = new SchemaFeatures($config, app('db'));

    expect($features->enabled('customers'))->toBeTrue();
});

it('returns false for an unknown module name', function (): void {
    /** @var ConfigRepository $config */
    $config = app(ConfigRepository::class);
    $config->set('payments.schema.not_a_module', true);

    $resolver = recordingResolver();
    $features = new SchemaFeatures($config, $resolver);

    expect($features->enabled('not_a_module'))->toBeFalse()
        ->and($resolver->calls)->toBe(0)
        ->and($features->tableFor('customers'))->toBe('payment_customers')
        ->and($features->tableFor('not_a_module'))->toBeNull();
});
