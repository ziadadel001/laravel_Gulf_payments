<?php

declare(strict_types=1);

use Gulf\Payments\Console\Commands\DoctorCommand;
use Gulf\Payments\Diagnostics\DoctorRuleRegistry;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * DoctorCommand is NOT registered by the shared PaymentsServiceProvider (the
 * integrator does that). It is constructed and run directly here, bypassing
 * Artisan registration entirely — Command::run($input, $output) only needs
 * setLaravel() for container-resolved dependencies.
 *
 * @param  array<string, mixed>  $options
 * @return array{exitCode: int, output: string}
 */
function runDoctorCommand(array $options = []): array
{
    $command = new DoctorCommand(DoctorRuleRegistry::withBuiltIns());
    $command->setLaravel(app());

    $input = new ArrayInput($options);
    $output = new BufferedOutput;

    $exitCode = $command->run($input, $output);

    return ['exitCode' => $exitCode, 'output' => $output->fetch()];
}

beforeEach(function (): void {
    // A healthy app: every env key present, every gateway webhook secret set,
    // and the 3 safety-net jobs self-schedule via auto_register.
    putenv('STRIPE_SECRET=sk_test_123');
    putenv('STRIPE_KEY=pk_test_123');
    putenv('STRIPE_WEBHOOK_SECRET=whsec_test_123');

    config()->set('payments.gateways.stripe.webhook_secret', 'whsec_test_123');
    config()->set('payments.schedule.auto_register', true);
});

afterEach(function (): void {
    putenv('STRIPE_SECRET');
    putenv('STRIPE_KEY');
    putenv('STRIPE_WEBHOOK_SECRET');
});

it('exits 0 on a healthy app', function (): void {
    $result = runDoctorCommand(['--json' => true]);

    $decoded = json_decode($result['output'], true);

    expect($result['exitCode'])->toBe(0)
        ->and($decoded)->toBeArray()
        ->and(collect($decoded)->pluck('status')->unique()->all())->toBe(['ok']);
});

it('renders a pretty table by default', function (): void {
    $result = runDoctorCommand();

    expect($result['exitCode'])->toBe(0)
        ->and($result['output'])->toContain('Check')
        ->and($result['output'])->toContain('webhook_secret');
});

it('fails the webhook_secret rule when webhooks are enabled with an empty secret', function (): void {
    config()->set('payments.gateways.stripe.webhook_secret', '');

    $result = runDoctorCommand(['--json' => true]);

    $decoded = json_decode($result['output'], true);
    $rule = collect($decoded)->firstWhere('key', 'webhook_secret');

    expect($rule)->not->toBeNull()
        ->and($rule['status'])->toBe('error')
        ->and($result['exitCode'])->toBe(2);
});

it('treats a warning as exit 1 by default and exit 2 under --strict', function (): void {
    // Break a warning-severity rule only (leave webhook_secret/migrations/etc alone):
    // an unrecognized flow param key.
    config()->set('payments.flows.pay_now.params.typo_key', 'oops');

    $warn = runDoctorCommand(['--json' => true]);
    $decodedWarn = json_decode($warn['output'], true);
    $warnRule = collect($decodedWarn)->firstWhere('key', 'flow_param_keys');

    expect($warnRule['status'])->toBe('warning')
        ->and($warn['exitCode'])->toBe(1);

    $strict = runDoctorCommand(['--json' => true, '--strict' => true]);

    expect($strict['exitCode'])->toBe(2);
});

it('warns on status_endpoint_auth when enabled with the bare default middleware', function (): void {
    config()->set('payments.http.status_endpoint.enabled', true);
    config()->set('payments.http.status_endpoint.middleware', ['web', 'auth']);

    $result = runDoctorCommand(['--json' => true]);
    $decoded = json_decode($result['output'], true);
    $rule = collect($decoded)->firstWhere('key', 'status_endpoint_auth');

    expect($rule)->not->toBeNull()
        ->and($rule['status'])->toBe('warning')
        ->and($result['exitCode'])->toBe(1);
});

it('runs the prod checks without throwing when --prod is passed', function (): void {
    $result = runDoctorCommand(['--json' => true, '--prod' => true]);

    $decoded = json_decode($result['output'], true);

    expect($result['exitCode'])->toBe(0)
        ->and(collect($decoded)->pluck('key'))->toContain('webhook_processed_lag')
        ->and(collect($decoded)->pluck('key'))->toContain('due_balance_backlog');
});
