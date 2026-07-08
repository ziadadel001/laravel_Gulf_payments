<?php

declare(strict_types=1);

use Gulf\Payments\Console\Commands\WebhookListenCommand;
use Illuminate\Contracts\Console\Kernel;

/*
 * WAVE3_BRIEF item F: `payments:webhook:listen` — guidance only, never spawns
 * a process.
 */

beforeEach(function (): void {
    /** @var Kernel $kernel */
    $kernel = $this->app->make(Kernel::class);
    $kernel->registerCommand($this->app->make(WebhookListenCommand::class));
});

it('prints the stripe listen command, secret placement, and a replay curl', function (): void {
    // NOTE: each substring below must be UNIQUE across the printed lines —
    // Laravel's expectsOutputToContain() mock matches expectations in
    // definition order per output line, so two expected substrings that both
    // occur on the same (or an overlapping) line can starve a later one of a
    // match even though it is genuinely present.
    $this->artisan('payments:webhook:listen')
        ->expectsOutputToContain('stripe listen --forward-to http://localhost/payments/webhook/stripe')
        ->expectsOutputToContain('STRIPE_WEBHOOK_SECRET=')
        ->expectsOutputToContain('stripe trigger payment_intent.succeeded')
        ->expectsOutputToContain('curl -X POST')
        ->assertExitCode(0);
});

it('never spawns a tunnel process (guidance-only messaging is present)', function (): void {
    $this->artisan('payments:webhook:listen')
        ->expectsOutputToContain('never spawns a process')
        ->assertExitCode(0);
});

it('honors a custom --url override', function (): void {
    $this->artisan('payments:webhook:listen', ['--url' => 'https://example.test'])
        ->expectsOutputToContain('https://example.test/payments/webhook/stripe')
        ->assertExitCode(0);
});
