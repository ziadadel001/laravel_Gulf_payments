<?php

declare(strict_types=1);

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorStatus;
use Gulf\Payments\Diagnostics\Rules\ConnectWebhookSecretRule;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

/*
 * v2.0.0 Wave 3 — payments:doctor 'connect_webhook_secret': WARNS when the
 * connected_accounts module is on but the SEPARATE connect webhook secret is
 * empty (the /connect route then never registers and account.* events go
 * un-ingested).
 */

function connectRuleContext(): DoctorContext
{
    return new DoctorContext(app('config'), app(), false);
}

it('is ok when the connected_accounts module is off (the default)', function (): void {
    $result = (new ConnectWebhookSecretRule)->run(connectRuleContext());

    expect($result->status)->toBe(DoctorStatus::Ok)
        ->and($result->key)->toBe('connect_webhook_secret')
        ->and($result->message)->toContain('not enabled');
});

it('warns when the module is on but the connect webhook secret is empty', function (): void {
    loadPaymentModule('connected_accounts');
    config()->set('payments.gateways.stripe.connect.webhook_secret', null);

    $result = (new ConnectWebhookSecretRule)->run(connectRuleContext());

    expect($result->status)->toBe(DoctorStatus::Warning)
        ->and($result->message)->toContain('connect.webhook_secret');
});

it('is ok when the module is on and the connect webhook secret is set', function (): void {
    loadPaymentModule('connected_accounts');
    config()->set('payments.gateways.stripe.connect.webhook_secret', 'whsec_connect_ok');

    $result = (new ConnectWebhookSecretRule)->run(connectRuleContext());

    expect($result->status)->toBe(DoctorStatus::Ok)
        ->and($result->message)->toContain('is set');
});
