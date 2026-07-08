<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\ActionType;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Facades\Payments;
use Illuminate\Support\Carbon;

/**
 * The FakeGatewayDriver presets (declinedCard / requiresAction3ds) and the
 * FakePaymentManager::travel() clock helper — additive testing sugar.
 */
beforeEach(function (): void {
    $this->fake = Payments::fake();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
});

it('declinedCard() makes the next charge hard-decline', function (): void {
    $this->fake->driver()->declinedCard();

    $threw = null;

    try {
        Payments::flow('pay_now')
            ->charge(Money::of('9.99', 'USD'))
            ->idempotencyKey('preset-decline')
            ->execute();
    } catch (PaymentDeclinedException $e) {
        $threw = $e;
    }

    expect($threw)->toBeInstanceOf(PaymentDeclinedException::class)
        ->and($threw->getMessage())->toBe('card_declined')
        ->and($threw->declineCode())->toBe('card_declined');
});

it('requiresAction3ds() returns a client-confirm next-action', function (): void {
    $this->fake->driver()->requiresAction3ds('pi_secret_abc');

    $pending = Payments::flow('pay_now')
        ->charge(Money::of('20.00', 'USD'))
        ->idempotencyKey('preset-3ds')
        ->execute();

    expect($pending->requiresAction())->toBeTrue()
        ->and($pending->status())->toBe(PaymentStatus::RequiresAction)
        ->and($pending->clientSecret())->toBe('pi_secret_abc')
        ->and($pending->action()?->type)->toBe(ActionType::ClientConfirm);
});

it('travel() advances the frozen clock', function (): void {
    $before = CarbonImmutable::now();

    $result = $this->fake->travel(days: 1, hours: 2);

    $elapsedSeconds = CarbonImmutable::now()->getTimestamp() - $before->getTimestamp();

    expect($result)->toBe($this->fake)
        ->and(CarbonImmutable::now()->greaterThan($before))->toBeTrue()
        ->and($elapsedSeconds)->toBeGreaterThanOrEqual(26 * 3600);
});
