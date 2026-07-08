<?php

declare(strict_types=1);

use Gulf\Payments\Data\ParamSchema;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\Support\ConfigValidator;

/**
 * DescribesParams + ParamSchema + ConfigValidator param validation (Wave 3).
 *
 * The shipped strategies self-describe their params; ConfigValidator validates a
 * flow's configured params against that schema — logged at debug by default,
 * hard-failing the boot under config('payments.validation.strict_params').
 */
it('describes its params via a ParamSchema', function (): void {
    $schema = (new PaymentIntentFlow)->describeParams();

    expect($schema)->toBeInstanceOf(ParamSchema::class)
        ->and($schema->keys())->toBe(['capture', 'confirmation', 'sca'])
        ->and($schema->get('capture')?->default)->toBe('automatic')
        ->and($schema->get('capture')?->allowed)->toBe(['automatic', 'manual'])
        ->and($schema->has('bogus'))->toBeFalse();
});

it('accepts a well-formed flow config (no throw), strict or not', function (): void {
    config()->set('payments.validation.strict_params', true);
    config()->set('payments.flows.custom', [
        'gateway' => 'stripe',
        'strategy' => 'payment_intent',
        'params' => ['capture' => 'manual', 'confirmation' => 'webhook', 'sca' => 'required'],
    ]);

    app(ConfigValidator::class)->validate();

    expect(true)->toBeTrue();
});

it('logs an unknown param at debug by default without throwing', function (): void {
    // strict_params defaults to false (config key absent) — must NOT throw.
    config()->set('payments.flows.custom', [
        'gateway' => 'stripe',
        'strategy' => 'payment_intent',
        'params' => ['capture' => 'automatic', 'totally_bogus' => 'x'],
    ]);

    app(ConfigValidator::class)->validate();

    expect(true)->toBeTrue();
});

it('fails the boot on an unknown flow param under strict_params', function (): void {
    config()->set('payments.validation.strict_params', true);
    config()->set('payments.flows.custom', [
        'gateway' => 'stripe',
        'strategy' => 'payment_intent',
        'params' => ['totally_bogus' => 'x'],
    ]);

    app(ConfigValidator::class)->validate();
})->throws(GatewayConfigurationException::class, 'unknown param [totally_bogus]');

it('fails the boot on a disallowed param value under strict_params', function (): void {
    config()->set('payments.validation.strict_params', true);
    config()->set('payments.flows.custom', [
        'gateway' => 'stripe',
        'strategy' => 'payment_intent',
        'params' => ['capture' => 'sometimes'],
    ]);

    app(ConfigValidator::class)->validate();
})->throws(GatewayConfigurationException::class, 'disallowed value');
