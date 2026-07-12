<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Paymob\PaymobHmac;

const PAYMOB_HMAC_SECRET = 'HMACSECRET0000000000000000000000';

/**
 * The exact worked-example concatenation from PAYMOB_API_RESEARCH.md §4d — the
 * ground-truth string Paymob's own docs publish for the sample transaction. This
 * locks the 20-value field order + bool/number rendering; a re-sort or a
 * bool-as-"1" regression fails here loudly.
 */
const PAYMOB_WORKED_EXAMPLE_CONCAT =
    '1000002024-06-13T11:33:44.592345EGPfalsefalse1920364654097558truefalsefalsefalsetruefalse217503754302852false2346MasterCardcardtrue';

/**
 * The webhook `obj` node whose values reproduce the worked example (RESEARCH §4b).
 *
 * @return array<string, mixed>
 */
function paymobWorkedExampleObj(): array
{
    return [
        'amount_cents' => 100000,
        'created_at' => '2024-06-13T11:33:44.592345',
        'currency' => 'EGP',
        'error_occured' => false,
        'has_parent_transaction' => false,
        'id' => 192036465,
        'integration_id' => 4097558,
        'is_3d_secure' => true,
        'is_auth' => false,
        'is_capture' => false,
        'is_refunded' => false,
        'is_standalone_payment' => true,
        'is_voided' => false,
        'order' => ['id' => 217503754, 'merchant_order_id' => null],
        'owner' => 302852,
        'pending' => false,
        'source_data' => ['pan' => '2346', 'sub_type' => 'MasterCard', 'type' => 'card'],
        'success' => true,
    ];
}

/**
 * The SAME transaction as a flat return query (string values, `order` fallback).
 *
 * @return array<string, mixed>
 */
function paymobWorkedExampleReturn(): array
{
    return [
        'amount_cents' => '100000',
        'created_at' => '2024-06-13T11:33:44.592345',
        'currency' => 'EGP',
        'error_occured' => 'false',
        'has_parent_transaction' => 'false',
        'id' => '192036465',
        'integration_id' => '4097558',
        'is_3d_secure' => 'true',
        'is_auth' => 'false',
        'is_capture' => 'false',
        'is_refunded' => 'false',
        'is_standalone_payment' => 'true',
        'is_voided' => 'false',
        'order' => '217503754',
        'owner' => '302852',
        'pending' => 'false',
        'source_data.pan' => '2346',
        'source_data.sub_type' => 'MasterCard',
        'source_data.type' => 'card',
        'success' => 'true',
    ];
}

beforeEach(function (): void {
    $this->hmac = new PaymobHmac(PAYMOB_HMAC_SECRET);
});

it('builds the documented worked-example concatenation from a webhook obj', function (): void {
    expect($this->hmac->concatenateWebhook(paymobWorkedExampleObj()))
        ->toBe(PAYMOB_WORKED_EXAMPLE_CONCAT);
});

it('builds the identical concatenation from the flat return (order fallback)', function (): void {
    expect($this->hmac->concatenateReturn(paymobWorkedExampleReturn()))
        ->toBe(PAYMOB_WORKED_EXAMPLE_CONCAT);
});

it('reads order_id in preference to the order fallback on a return', function (): void {
    $query = paymobWorkedExampleReturn();
    unset($query['order']);
    $query['order_id'] = '217503754';

    expect($this->hmac->concatenateReturn($query))->toBe(PAYMOB_WORKED_EXAMPLE_CONCAT);
});

it('computes an HMAC-SHA512 hex digest matching the reference implementation', function (): void {
    $expected = hash_hmac('sha512', PAYMOB_WORKED_EXAMPLE_CONCAT, PAYMOB_HMAC_SECRET);

    expect($this->hmac->compute(PAYMOB_WORKED_EXAMPLE_CONCAT))
        ->toBe($expected)
        ->toMatch('/^[0-9a-f]{128}$/'); // sha512 hex
});

it('verifies a correct signature via hash_equals', function (): void {
    $signed = $this->hmac->signWebhook(paymobWorkedExampleObj());

    expect($this->hmac->verifyWebhook(paymobWorkedExampleObj(), $signed))->toBeTrue()
        ->and($this->hmac->verify(PAYMOB_WORKED_EXAMPLE_CONCAT, $signed))->toBeTrue();
});

it('rejects a tampered field', function (): void {
    $signed = $this->hmac->signWebhook(paymobWorkedExampleObj());

    $tampered = paymobWorkedExampleObj();
    $tampered['amount_cents'] = 999999; // attacker inflates the amount

    expect($this->hmac->verifyWebhook($tampered, $signed))->toBeFalse();
});

it('rejects a signature made with a different secret', function (): void {
    $signedElsewhere = (new PaymobHmac('OTHERSECRET'))->signWebhook(paymobWorkedExampleObj());

    expect($this->hmac->verifyWebhook(paymobWorkedExampleObj(), $signedElsewhere))->toBeFalse();
});

it('produces the same digest for a webhook and its flat-return twin (both key maps, one algorithm)', function (): void {
    expect($this->hmac->signWebhook(paymobWorkedExampleObj()))
        ->toBe($this->hmac->signReturn(paymobWorkedExampleReturn()));
});
