<?php

declare(strict_types=1);

/**
 * Regression guard for the opt-in Stripe webhook controller stub. It shipped delegating to
 * `Payments::handleWebhook('stripe', $event)` — a method that does not exist anywhere — so as
 * published it silently dropped every event (200, no state advance), and uncommenting the
 * invited line threw BadMethodCallException. The supported re-entry is the package's own
 * WebhookController; this test locks that the stub delegates to it and never references the
 * dead method again.
 */
it('ships a Stripe webhook controller stub that delegates to the package WebhookController (not a nonexistent method)', function (): void {
    $stub = (string) file_get_contents(dirname(__DIR__, 2).'/stubs/stripe/StripeWebhookController.php.stub');

    expect($stub)
        // The dead delegation that shipped must be gone.
        ->not->toContain('handleWebhook')
        // It delegates to the real, supported ingress entry point.
        ->toContain('Gulf\\Payments\\Webhooks\\WebhookController')
        ->toContain("\$webhooks(\$request, 'stripe')")
        // And it does NOT try to re-enter with an already-parsed event.
        ->not->toContain('parseWebhook');
});

it('is syntactically valid PHP', function (): void {
    $path = dirname(__DIR__, 2).'/stubs/stripe/StripeWebhookController.php.stub';

    $output = [];
    $exit = 0;
    exec(escapeshellarg(PHP_BINARY).' -l '.escapeshellarg($path).' 2>&1', $output, $exit);

    expect($exit)->toBe(0, implode("\n", $output));
});
