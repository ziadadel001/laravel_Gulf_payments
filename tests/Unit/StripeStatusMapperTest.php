<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Gateways\Stripe\StripeStatusMapper;

beforeEach(function () {
    $this->mapper = new StripeStatusMapper;
});

dataset('intent_statuses', [
    ['requires_payment_method', PaymentStatus::Created],
    ['requires_confirmation', PaymentStatus::Created],
    ['requires_action', PaymentStatus::RequiresAction],
    ['processing', PaymentStatus::Processing],
    ['requires_capture', PaymentStatus::RequiresCapture],
    ['succeeded', PaymentStatus::Succeeded],
    ['canceled', PaymentStatus::Canceled],
]);

it('maps every known PaymentIntent status', function (string $native, PaymentStatus $expected) {
    expect($this->mapper->fromPaymentIntentStatus($native))->toBe($expected);
})->with('intent_statuses');

it('throws UnmappedGatewayStatus on an unknown PaymentIntent status', function () {
    $this->mapper->fromPaymentIntentStatus('teleported');
})->throws(UnmappedGatewayStatus::class);

it('carries the gateway and native status in the unmapped exception context', function () {
    try {
        $this->mapper->fromPaymentIntentStatus('teleported', ['gateway_reference' => 'pi_x']);
        $this->fail('expected UnmappedGatewayStatus');
    } catch (UnmappedGatewayStatus $e) {
        expect($e->context())
            ->toMatchArray([
                'gateway' => 'stripe',
                'native_status' => 'teleported',
                'gateway_reference' => 'pi_x',
            ]);
    }
});

dataset('checkout_statuses', [
    ['open', PaymentStatus::Processing],
    ['complete', PaymentStatus::Processing],
    ['expired', PaymentStatus::Expired],
]);

it('maps checkout session statuses (complete is non-terminal Processing)', function (string $native, PaymentStatus $expected) {
    expect($this->mapper->fromCheckoutSessionStatus($native))->toBe($expected);
})->with('checkout_statuses');

it('throws on an unknown checkout session status', function () {
    $this->mapper->fromCheckoutSessionStatus('quantum');
})->throws(UnmappedGatewayStatus::class);

dataset('event_types', [
    ['payment_intent.succeeded', PaymentStatus::Succeeded],
    ['payment_intent.processing', PaymentStatus::Processing],
    ['payment_intent.payment_failed', PaymentStatus::Failed],
    ['payment_intent.requires_action', PaymentStatus::RequiresAction],
    ['payment_intent.amount_capturable_updated', PaymentStatus::RequiresCapture],
    ['payment_intent.canceled', PaymentStatus::Canceled],
    ['checkout.session.completed', PaymentStatus::Processing],
    ['checkout.session.expired', PaymentStatus::Expired],
    ['charge.refunded', PaymentStatus::Refunded],
    ['charge.refund.updated', PaymentStatus::Refunded],
    // WAVE 1 (v2.0.0, refunds): refund-lifecycle events recognized as inert
    // placeholders (Processing) — WebhookController routes them to
    // RefundSync::syncLifecycle, never the transitioner.
    ['refund.created', PaymentStatus::Processing],
    ['refund.updated', PaymentStatus::Processing],
    ['refund.failed', PaymentStatus::Processing],
    ['charge.dispute.created', PaymentStatus::Disputed],
    // WAVE 2: recognized so the parser surfaces these instead of dropping them;
    // WebhookController routes them to DisputeSync/PayoutSync INSTEAD of the
    // transitioner, so these statuses are never actually applied to a payment
    // (see StripeStatusMapper::fromEventType's docblock).
    ['charge.dispute.updated', PaymentStatus::Disputed],
    ['charge.dispute.closed', PaymentStatus::Disputed],
    ['payout.paid', PaymentStatus::Processing],
    ['payout.failed', PaymentStatus::Processing],
    ['payout.updated', PaymentStatus::Processing],
    // WAVE 2 (save_card): setup_intent.* are mainline (transitioner-applied).
    ['setup_intent.succeeded', PaymentStatus::Succeeded],
    ['setup_intent.setup_failed', PaymentStatus::Failed],
    ['setup_intent.requires_action', PaymentStatus::RequiresAction],
    ['setup_intent.canceled', PaymentStatus::Canceled],
    ['setup_intent.processing', PaymentStatus::Processing],
    // WAVE 5 (money movement): transfer.* are a SIDE BRANCH — WebhookController
    // routes them to TransferSync, never the transitioner, so Processing here is
    // an inert placeholder (like payout.*). A parser regression that dropped one
    // of these would silently 200-IGNORE every transfer webhook in production
    // while leaving the suite green — MF-7 pins the recognition.
    ['transfer.created', PaymentStatus::Processing],
    ['transfer.reversed', PaymentStatus::Processing],
    ['transfer.updated', PaymentStatus::Processing],
    // WAVE 2 (customers/vault): customer.* and payment_method.* are ALSO a side
    // branch (CustomerSync / VaultSync) — inert Processing placeholders never
    // applied to a payment, pinned here for the same no-silent-gap reason.
    ['customer.created', PaymentStatus::Processing],
    ['customer.updated', PaymentStatus::Processing],
    ['customer.deleted', PaymentStatus::Processing],
    ['payment_method.attached', PaymentStatus::Processing],
    ['payment_method.detached', PaymentStatus::Processing],
    ['payment_method.automatically_updated', PaymentStatus::Processing],
]);

it('maps every documented webhook event type', function (string $type, PaymentStatus $expected) {
    expect($this->mapper->fromEventType($type))->toBe($expected);
})->with('event_types');

it('returns null for an unrecognized webhook event type', function () {
    expect($this->mapper->fromEventType('customer.subscription.created'))->toBeNull();
});

it('IGNORES setup_intent.created (null, like payment_intent.created) — Fable finding 2', function () {
    // Mapping setup_intent.created to Processing would advance a save_card row
    // Created -> Processing before confirmation, making the later
    // setup_intent.requires_action an illegal processing -> requires_action edge.
    expect($this->mapper->fromEventType('setup_intent.created'))->toBeNull()
        ->and($this->mapper->fromEventType('payment_intent.created'))->toBeNull();
});
