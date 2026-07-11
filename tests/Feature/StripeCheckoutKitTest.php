<?php

declare(strict_types=1);

use Gulf\Payments\PaymentsServiceProvider;
use Illuminate\Support\ServiceProvider;

/*
 * v2.1 items B-3 + B-4 — the opt-in browser checkout kit. These assert the
 * SHIPPED stub / adapter files exist and carry their money-safety + event
 * contracts. They are filesystem-only (no DB, no gateway) so they stay light.
 */

/** Package root (…/tests/Feature → up two). */
function kitRoot(): string
{
    return dirname(__DIR__, 2);
}

// --- B-3: checkout controller + route STUB -----------------------------------

it('ships the opt-in checkout controller stub', function (): void {
    $path = kitRoot().'/stubs/stripe/CheckoutController.php.stub';

    expect(file_exists($path))->toBeTrue();

    $src = (string) file_get_contents($path);

    // It is the payment-initiation touchpoint: one facade call + action JSON.
    expect($src)->toContain('namespace App\Http\Controllers\Payments;')
        ->and($src)->toContain("Payments::flow('pay_now')")
        ->and($src)->toContain('->charge(')
        ->and($src)->toContain('->execute()')
        ->and($src)->toContain("'client_secret' => \$pending->clientSecret()")
        ->and($src)->toContain("'redirect_url' => \$pending->redirectUrl()");
});

it('makes the checkout stub amount server-authoritative, never browser-supplied', function (): void {
    $src = (string) file_get_contents(kitRoot().'/stubs/stripe/CheckoutController.php.stub');

    // The amount is derived from the persisted order, and there is a LOUD,
    // unmissable warning that a request-supplied amount is forbidden.
    expect($src)->toContain('MONEY SAFETY')
        ->and($src)->toContain('SERVER-AUTHORITATIVE')
        ->and($src)->toContain('Money::ofMinor((int) $order->total_minor');

    // It must NOT read the amount from the HTTP request.
    expect($src)->not->toContain('$request->input')
        ->and($src)->not->toContain('$request->get')
        ->and($src)->not->toContain("request('amount')");
});

it('ships the opt-in checkout route stub behind auth', function (): void {
    $path = kitRoot().'/stubs/stripe/routes-stripe-checkout.php.stub';

    expect(file_exists($path))->toBeTrue();

    $src = (string) file_get_contents($path);

    expect($src)->toContain('CheckoutController::class')
        ->and($src)->toContain('payments/checkout/{order}')
        ->and($src)->toContain("'auth'")
        ->and($src)->toContain("->name('payments.checkout')");
});

// --- B-4: Stripe.js confirm adapter ------------------------------------------

it('ships the opt-in stripe-confirm.js adapter', function (): void {
    $path = kitRoot().'/resources/js/stripe-confirm.js';

    expect(file_exists($path))->toBeTrue();

    $src = (string) file_get_contents($path);

    // Binds BOTH agnostic-core events to the matching Stripe.js confirm call.
    expect($src)->toContain('payments:requires-action')
        ->and($src)->toContain('payments:requires-setup')
        ->and($src)->toContain('confirmCardPayment')
        ->and($src)->toContain('confirmCardSetup')
        // Publishable key comes from config (STRIPE_KEY), never hardcoded.
        ->and($src)->toContain('data-stripe-key')
        ->and($src)->toContain('js.stripe.com/v3');
});

it('publishes stripe-confirm.js via the existing payments-frontend tag (no provider change needed)', function (): void {
    // The frontend tag publishes the whole resources/js directory, so the new
    // adapter rides along beside confirm.js with zero provider edits.
    $paths = ServiceProvider::pathsToPublish(PaymentsServiceProvider::class, 'payments-frontend');

    $jsSource = null;
    foreach ($paths as $source => $dest) {
        $normalized = str_replace('\\', '/', (string) $source);
        if (str_ends_with(rtrim($normalized, '/'), 'resources/js')) {
            $jsSource = $source;
            break;
        }
    }

    expect($jsSource)->not->toBeNull();
    expect(file_exists($jsSource.'/stripe-confirm.js'))->toBeTrue();
    expect(file_exists($jsSource.'/confirm.js'))->toBeTrue();
});
