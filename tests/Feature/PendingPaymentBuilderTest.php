<?php

declare(strict_types=1);

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\PaymentSucceeded;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\PaymentManager;
use Gulf\Payments\Tests\Support\EchoFlow;
use Gulf\Payments\Tests\Support\EchoGatewayDriver;
use Gulf\Payments\Tests\Support\Order;
use Illuminate\Support\Facades\Schema;

beforeEach(function (): void {
    // A network-free gateway + a registered echo strategy on the pay_now flow.
    config()->set('payments.gateways.echo', ['driver' => EchoGatewayDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'echo');
    config()->set('payments.flows.pay_now.strategy', 'echo_flow');

    $this->app->make(GatewayManager::class)->registerFlow(EchoFlow::name(), EchoFlow::class);

    EchoFlow::$lastContext = null;

    Schema::create('test_orders', function ($table): void {
        $table->id();
    });
});

it('assembles a FlowContext with the right amount, params and idempotency key', function (): void {
    $pending = Payments::flow('pay_now')
        ->charge(Money::of('12.50', 'USD'))
        ->idempotencyKey('order-42')
        ->metadata(['order_id' => 42])
        ->execute();

    $ctx = EchoFlow::$lastContext;

    expect($ctx)->not->toBeNull()
        ->and($ctx->amount->minorUnits())->toBe(1250)
        ->and($ctx->amount->currency())->toBe('USD')
        ->and($ctx->idempotencyKey)->toBe('order-42')
        ->and($ctx->metadata)->toBe(['order_id' => 42])
        ->and($ctx->params)->toMatchArray(['capture' => 'automatic'])
        ->and($pending->status())->toBe(PaymentStatus::Succeeded);
});

it('persists the created row before the gateway call', function (): void {
    $pending = Payments::flow('pay_now')
        ->charge(Money::of('9.99', 'USD'))
        ->idempotencyKey('order-persist')
        ->execute();

    $row = Payment::query()->where('idempotency_key', 'order-persist')->first();

    expect($row)->not->toBeNull()
        ->and($row->flow())->toBe('pay_now')
        ->and($row->gateway())->toBe('echo')
        ->and($row->strategy())->toBe('echo_flow')
        ->and($pending->gatewayReference())->toStartWith('pi_echo_');
});

it('lets via() override the flow gateway', function (): void {
    config()->set('payments.gateways.echo2', ['driver' => EchoGatewayDriver::class]);

    Payments::flow('pay_now')
        ->charge(Money::of('5.00', 'USD'))
        ->idempotencyKey('order-via')
        ->via('echo2')
        ->execute();

    $row = Payment::query()->where('idempotency_key', 'order-via')->first();

    expect($row->gateway())->toBe('echo2');
});

it('attaches a polymorphic subject via for()', function (): void {
    $order = Order::query()->create();

    Payments::flow('pay_now')
        ->for($order)
        ->charge(Money::of('1.00', 'USD'))
        ->idempotencyKey('order-subject')
        ->execute();

    $row = Payment::query()->where('idempotency_key', 'order-subject')->first();

    expect($row->subject_type)->toBe($order->getMorphClass())
        ->and((int) $row->subject_id)->toBe($order->getKey());
});

it('fires a payment-scoped onSucceeded callback for its own payment only', function (): void {
    $fired = [];

    Payments::flow('pay_now')
        ->charge(Money::of('2.00', 'USD'))
        ->idempotencyKey('order-A')
        ->onSucceeded(function (Payment $p) use (&$fired): void {
            $fired[] = $p->idempotencyKey();
        })
        ->execute();

    // A second, independent payment with no callback must not leak into it.
    Payments::flow('pay_now')
        ->charge(Money::of('2.00', 'USD'))
        ->idempotencyKey('order-B')
        ->execute();

    expect($fired)->toBe(['order-A']);
});

it('does not fire another payment\'s scoped callback', function (): void {
    $firedForA = 0;

    Payments::flow('pay_now')
        ->charge(Money::of('2.00', 'USD'))
        ->idempotencyKey('scoped-A')
        ->onSucceeded(function () use (&$firedForA): void {
            $firedForA++;
        })
        ->execute();

    $before = $firedForA;

    Payments::flow('pay_now')
        ->charge(Money::of('2.00', 'USD'))
        ->idempotencyKey('scoped-B')
        ->execute();

    expect($firedForA)->toBe($before)->toBe(1);
});

it('throws when no terminal amount verb is set', function (): void {
    Payments::flow('pay_now')->idempotencyKey('no-amount')->execute();
})->throws(GatewayConfigurationException::class);

it('dispatches the PaymentSucceeded domain event after execute', function (): void {
    $seen = false;

    $this->app->make('events')->listen(PaymentSucceeded::class, function () use (&$seen): void {
        $seen = true;
    });

    Payments::flow('pay_now')
        ->charge(Money::of('3.00', 'USD'))
        ->idempotencyKey('order-event')
        ->execute();

    expect($seen)->toBeTrue();
});

it('resolves the same PaymentManager behind the facade', function (): void {
    expect($this->app->make(PaymentManager::class))->toBeInstanceOf(PaymentManager::class);
});

// --- v2.1 (B-1): gateway_options passthrough ------------------------------

it('defaults gatewayOptions to an empty array (byte-identical to v2.0)', function (): void {
    Payments::flow('pay_now')
        ->charge(Money::of('4.00', 'USD'))
        ->idempotencyKey('go-default')
        ->execute();

    expect(EchoFlow::$lastContext->gatewayOptions)->toBe([]);
});

it('threads config gateway_options into FlowContext.gatewayOptions', function (): void {
    config()->set('payments.flows.pay_now.params.gateway_options', [
        'statement_descriptor' => 'ACME STORE',
        'receipt_email' => 'buyer@example.com',
    ]);

    Payments::flow('pay_now')
        ->charge(Money::of('4.00', 'USD'))
        ->idempotencyKey('go-config')
        ->execute();

    expect(EchoFlow::$lastContext->gatewayOptions)->toBe([
        'statement_descriptor' => 'ACME STORE',
        'receipt_email' => 'buyer@example.com',
    ]);
});

it('threads builder withGatewayOptions() into FlowContext.gatewayOptions', function (): void {
    Payments::flow('pay_now')
        ->charge(Money::of('4.00', 'USD'))
        ->idempotencyKey('go-builder')
        ->withGatewayOptions(['receipt_email' => 'buyer@example.com'])
        ->execute();

    expect(EchoFlow::$lastContext->gatewayOptions)->toBe([
        'receipt_email' => 'buyer@example.com',
    ]);
});

it('lets the builder win over config gateway_options on a key conflict', function (): void {
    config()->set('payments.flows.pay_now.params.gateway_options', [
        'statement_descriptor' => 'CONFIG DESC',
        'receipt_email' => 'config@example.com',
    ]);

    Payments::flow('pay_now')
        ->charge(Money::of('4.00', 'USD'))
        ->idempotencyKey('go-conflict')
        ->withGatewayOptions(['statement_descriptor' => 'BUILDER DESC'])
        ->execute();

    // Builder wins on the shared key; the config-only key survives.
    expect(EchoFlow::$lastContext->gatewayOptions)->toBe([
        'statement_descriptor' => 'BUILDER DESC',
        'receipt_email' => 'config@example.com',
    ]);
});

it('merges repeated withGatewayOptions() calls (later wins)', function (): void {
    Payments::flow('pay_now')
        ->charge(Money::of('4.00', 'USD'))
        ->idempotencyKey('go-repeat')
        ->withGatewayOptions(['receipt_email' => 'first@example.com', 'description' => 'keep'])
        ->withGatewayOptions(['receipt_email' => 'second@example.com'])
        ->execute();

    expect(EchoFlow::$lastContext->gatewayOptions)->toBe([
        'receipt_email' => 'second@example.com',
        'description' => 'keep',
    ]);
});
