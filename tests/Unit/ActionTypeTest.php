<?php

declare(strict_types=1);

use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\ActionType;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\Tests\Support\ProgrammableDriver;

/**
 * ActionType is a trailing, nullable field on RedirectAction; the flows stamp it
 * explicitly when they build a next-action (ClientConfirm when a client secret is
 * present, Redirect otherwise). Existing callers stay valid.
 */
function actionCtx(): FlowContext
{
    return new FlowContext(amount: Money::of('20.00', 'USD'), idempotencyKey: 'action-type-1');
}

it('defaults RedirectAction::$type to null so existing callers are unchanged', function (): void {
    $action = new RedirectAction(url: 'https://example.test/pay');

    expect($action->type)->toBeNull();
});

it('stamps ActionType::ClientConfirm when the driver action carries a client secret', function (): void {
    $driver = new ProgrammableDriver;
    $driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_sca',
        status: PaymentStatus::RequiresAction,
        action: new RedirectAction(url: 'https://example.test/sca', clientSecret: 'pi_sca_secret'),
    ));

    $result = (new PaymentIntentFlow)->initiate(actionCtx(), $driver);

    expect($result->action)->not->toBeNull()
        ->and($result->action->type)->toBe(ActionType::ClientConfirm)
        ->and($result->action->clientSecret)->toBe('pi_sca_secret'); // preserved
});

it('stamps ActionType::Redirect when the driver action has no client secret', function (): void {
    $driver = new ProgrammableDriver;
    $driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_redir',
        status: PaymentStatus::RequiresAction,
        action: new RedirectAction(url: 'https://example.test/redirect'),
    ));

    $result = (new PaymentIntentFlow)->initiate(actionCtx(), $driver);

    expect($result->action)->not->toBeNull()
        ->and($result->action->type)->toBe(ActionType::Redirect)
        ->and($result->action->url)->toBe('https://example.test/redirect');
});

it('preserves a type the driver already set', function (): void {
    $driver = new ProgrammableDriver;
    $driver->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_post',
        status: PaymentStatus::RequiresAction,
        action: new RedirectAction(
            url: 'https://example.test/post',
            method: 'POST',
            type: ActionType::RedirectPost,
        ),
    ));

    $result = (new PaymentIntentFlow)->initiate(actionCtx(), $driver);

    expect($result->action->type)->toBe(ActionType::RedirectPost);
});
