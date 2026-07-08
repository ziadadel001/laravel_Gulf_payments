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
]);

it('maps every documented webhook event type', function (string $type, PaymentStatus $expected) {
    expect($this->mapper->fromEventType($type))->toBe($expected);
})->with('event_types');

it('returns null for an unrecognized webhook event type', function () {
    expect($this->mapper->fromEventType('customer.subscription.created'))->toBeNull();
});
