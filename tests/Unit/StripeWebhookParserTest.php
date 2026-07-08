<?php

declare(strict_types=1);

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\Stripe\StripeConfig;
use Gulf\Payments\Gateways\Stripe\StripeStatusMapper;
use Gulf\Payments\Gateways\Stripe\StripeWebhookParser;

const WEBHOOK_SECRET = 'whsec_test_secret_0000000000000000';

function stripeFixture(string $name): string
{
    return (string) file_get_contents(__DIR__.'/../Fixtures/stripe/'.$name.'.json');
}

/**
 * Compute a valid Stripe-Signature header: "t=<ts>,v1=<hmac_sha256(t.payload)>".
 */
function stripeSignature(string $payload, ?int $timestamp = null, string $secret = WEBHOOK_SECRET): string
{
    $timestamp ??= time();
    $signature = hash_hmac('sha256', $timestamp.'.'.$payload, $secret);

    return "t={$timestamp},v1={$signature}";
}

function makeParser(string $secret = WEBHOOK_SECRET): StripeWebhookParser
{
    $config = new StripeConfig(
        secret: 'sk_test_x',
        publishable: null,
        webhookSecret: $secret,
        apiVersion: '2025-08-27.basil',
        timeout: 30,
        webhookTolerance: 300,
    );

    return new StripeWebhookParser($config, new StripeStatusMapper);
}

it('normalizes a valid payment_intent.succeeded event', function () {
    $payload = stripeFixture('event_payment_intent_succeeded');
    $headers = ['Stripe-Signature' => stripeSignature($payload)];

    $event = makeParser()->parse($payload, $headers);

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $event */
    expect($event->eventId)->toBe('evt_succeeded_0000000001')
        ->and($event->type)->toBe('payment_intent.succeeded')
        ->and($event->gatewayReference)->toBe('pi_3Success0000000001')
        ->and($event->status)->toBe(PaymentStatus::Succeeded)
        ->and($event->amountCaptured?->minorUnits())->toBe(12500)
        ->and($event->amountCaptured?->currency())->toBe('USD')
        ->and($event->occurredAt->getTimestamp())->toBe(1700000000);
});

it('accepts a lowercased array-wrapped signature header (Laravel style)', function () {
    $payload = stripeFixture('event_payment_intent_succeeded');
    $headers = ['stripe-signature' => [stripeSignature($payload)]];

    expect(makeParser()->parse($payload, $headers))->toBeInstanceOf(NormalizedEvent::class);
});

it('throws WebhookSignatureException on a bad signature', function () {
    $payload = stripeFixture('event_payment_intent_succeeded');
    $headers = ['Stripe-Signature' => 't='.time().',v1=deadbeef'];

    makeParser()->parse($payload, $headers);
})->throws(WebhookSignatureException::class);

it('throws WebhookSignatureException when signed with the wrong secret', function () {
    $payload = stripeFixture('event_payment_intent_succeeded');
    $headers = ['Stripe-Signature' => stripeSignature($payload, null, 'whsec_wrong')];

    makeParser()->parse($payload, $headers);
})->throws(WebhookSignatureException::class);

it('throws WebhookSignatureException when the timestamp is outside tolerance', function () {
    $payload = stripeFixture('event_payment_intent_succeeded');
    $stale = time() - 10_000;
    $headers = ['Stripe-Signature' => stripeSignature($payload, $stale)];

    makeParser()->parse($payload, $headers);
})->throws(WebhookSignatureException::class);

it('throws WebhookSignatureException when no webhook secret is configured', function () {
    $payload = stripeFixture('event_payment_intent_succeeded');
    $headers = ['Stripe-Signature' => stripeSignature($payload)];

    makeParser('')->parse($payload, $headers);
})->throws(WebhookSignatureException::class);

it('returns null for a well-formed but unknown event type', function () {
    $payload = stripeFixture('event_unknown_type');
    $headers = ['Stripe-Signature' => stripeSignature($payload)];

    expect(makeParser()->parse($payload, $headers))->toBeNull();
});

it('normalizes charge.refunded to the pi reference with the refund ledger', function () {
    $payload = stripeFixture('event_charge_refunded');
    $headers = ['Stripe-Signature' => stripeSignature($payload)];

    $event = makeParser()->parse($payload, $headers);

    /** @var NormalizedEvent $event */
    expect($event->type)->toBe('charge.refunded')
        ->and($event->gatewayReference)->toBe('pi_3Success0000000001')
        ->and($event->status)->toBe(PaymentStatus::Refunded)
        ->and($event->amountRefunded?->minorUnits())->toBe(5000)
        ->and($event->amountRefunded?->currency())->toBe('USD');
});

it('normalizes amount_capturable_updated to a held-authorization event', function () {
    $payload = stripeFixture('event_amount_capturable_updated');
    $headers = ['Stripe-Signature' => stripeSignature($payload)];

    $event = makeParser()->parse($payload, $headers);

    /** @var NormalizedEvent $event */
    expect($event->type)->toBe('payment_intent.amount_capturable_updated')
        ->and($event->gatewayReference)->toBe('pi_3Hold00000000000001')
        ->and($event->status)->toBe(PaymentStatus::RequiresCapture)
        ->and($event->amountAuthorized?->minorUnits())->toBe(10000);
});

/**
 * FOLLOW-UP #1: checkout.session.completed carries its payment_intent once the
 * session completes — the canonical reference is the pi_ (the earlier branch
 * wins), so a completed row keyed cs_ is reachable after the ingress upgrades it.
 */
it('normalizes checkout.session.completed to the pi_ reference when present', function () {
    $payload = stripeFixture('event_checkout_session_completed');
    $headers = ['Stripe-Signature' => stripeSignature($payload)];

    $event = makeParser()->parse($payload, $headers);

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $event */
    expect($event->type)->toBe('checkout.session.completed')
        ->and($event->gatewayReference)->toBe('pi_3Checkout0000000001')
        ->and($event->status)->toBe(PaymentStatus::Processing);
});

/**
 * FOLLOW-UP #1 (the core bug): a payment-mode Checkout Session has NO
 * payment_intent, so the ledger row was keyed on the cs_ id. On
 * checkout.session.expired the parser MUST fall back to that cs_ session id (NOT
 * return null), otherwise the abandoned row is stranded Created forever — the
 * expired event would be 200-Ignored and never reach the state machine.
 */
it('falls back to the cs_ session id on checkout.session.expired (payment_intent null)', function () {
    $payload = stripeFixture('event_checkout_session_expired');
    $headers = ['Stripe-Signature' => stripeSignature($payload)];

    $event = makeParser()->parse($payload, $headers);

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $event */
    expect($event->type)->toBe('checkout.session.expired')
        ->and($event->gatewayReference)->toBe('cs_test_0000000000000002')
        ->and($event->status)->toBe(PaymentStatus::Expired);
});

/**
 * WAVE 2: a Payout object carries no payment_intent at all — the parser must
 * key it on the payout's OWN id rather than dropping the event (a payout has
 * no payment row to match against; WebhookController routes payout.* entirely
 * around the payment-matching pipeline).
 */
it('normalizes payout.paid to its own po_ reference (no payment_intent on a payout)', function () {
    $payload = stripeFixture('event_payout_paid');
    $headers = ['Stripe-Signature' => stripeSignature($payload)];

    $event = makeParser()->parse($payload, $headers);

    expect($event)->toBeInstanceOf(NormalizedEvent::class);
    /** @var NormalizedEvent $event */
    expect($event->type)->toBe('payout.paid')
        ->and($event->gatewayReference)->toBe('po_3Payout0000000001')
        ->and($event->status)->toBe(PaymentStatus::Processing);
});
