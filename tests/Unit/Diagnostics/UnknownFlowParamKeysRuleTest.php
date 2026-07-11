<?php

declare(strict_types=1);

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorStatus;
use Gulf\Payments\Diagnostics\Rules\UnknownFlowParamKeysRule;

/*
 * v2.1 (B-1): the reserved 'gateway_options' passthrough must be a recognized
 * param on every shipped strategy so it is never flagged as a possible typo.
 */

function flowParamRuleContext(): DoctorContext
{
    return new DoctorContext(app('config'), app(), false);
}

it('does not flag gateway_options on the payment_intent strategy', function (): void {
    config()->set('payments.flows.pay_now.params.gateway_options', [
        'statement_descriptor' => 'ACME',
    ]);

    $result = (new UnknownFlowParamKeysRule)->run(flowParamRuleContext());

    expect($result->status)->toBe(DoctorStatus::Ok)
        ->and($result->key)->toBe('flow_param_keys');
});

it('does not flag gateway_options on the authorize_capture strategy', function (): void {
    config()->set('payments.flows.book_pay_later.params.gateway_options', [
        'description' => 'held booking',
    ]);

    $result = (new UnknownFlowParamKeysRule)->run(flowParamRuleContext());

    expect($result->status)->toBe(DoctorStatus::Ok);
});

it('does not flag gateway_options on the deposit_balance strategy', function (): void {
    config()->set('payments.flows.deposit_balance.params.gateway_options', [
        'receipt_email' => 'buyer@example.com',
    ]);

    $result = (new UnknownFlowParamKeysRule)->run(flowParamRuleContext());

    expect($result->status)->toBe(DoctorStatus::Ok);
});

it('still flags a genuine typo alongside a valid gateway_options key', function (): void {
    config()->set('payments.flows.pay_now.params.gateway_options', ['description' => 'ok']);
    config()->set('payments.flows.pay_now.params.captrue', 'automatic');

    $result = (new UnknownFlowParamKeysRule)->run(flowParamRuleContext());

    expect($result->status)->toBe(DoctorStatus::Warning)
        ->and($result->message)->toContain('pay_now.params.captrue')
        ->and($result->message)->not->toContain('gateway_options');
});
