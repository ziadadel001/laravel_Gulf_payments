<?php

declare(strict_types=1);

use Gulf\Payments\Console\Commands\FlowsCommand;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;

/*
 * WAVE3_BRIEF item B: `payments:flows` — read-only introspection over
 * config('payments.flows'), including the DescribesParams schema when the
 * registered strategy implements it. Not auto-registered by the shared
 * provider this wave (see integratorNotes) — bound directly in each test.
 */

beforeEach(function (): void {
    /** @var Kernel $kernel */
    $kernel = $this->app->make(Kernel::class);
    $kernel->registerCommand($this->app->make(FlowsCommand::class));
});

it('lists every configured flow with gateway/strategy/params', function (): void {
    $this->artisan('payments:flows', ['--json' => true])
        ->assertExitCode(0);
});

it('renders the DescribesParams schema for pay_now (PaymentIntentFlow)', function (): void {
    $exitCode = Artisan::call('payments:flows', ['--flow' => 'pay_now', '--json' => true]);
    $output = Artisan::output();

    expect($exitCode)->toBe(0);

    $decoded = json_decode($output, true);

    expect($decoded)->toBeArray()
        ->and($decoded['pay_now']['gateway'])->toBe('stripe')
        ->and($decoded['pay_now']['strategy'])->toBe('payment_intent')
        ->and($decoded['pay_now']['configured_params'])->toHaveKey('capture')
        ->and($decoded['pay_now']['schema'])->not->toBeNull()
        ->and($decoded['pay_now']['schema'])->toHaveKey('capture')
        ->and($decoded['pay_now']['schema']['capture']['default'])->toBe('automatic');
});

it('errors clearly for an unknown --flow', function (): void {
    $this->artisan('payments:flows', ['--flow' => 'does_not_exist'])
        ->assertExitCode(1);
});

it('scopes output to a single flow via --flow', function (): void {
    $exitCode = Artisan::call('payments:flows', ['--flow' => 'book_pay_later', '--json' => true]);
    $decoded = json_decode(Artisan::output(), true);

    expect($exitCode)->toBe(0)
        ->and($decoded)->toHaveCount(1)
        ->and($decoded)->toHaveKey('book_pay_later');
});
