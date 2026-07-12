<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Tap\TapHashstring;

const TAP_SECRET_KEY = 'sk_test_HASHSTRINGSECRET0000000000';

/**
 * WORKED EXAMPLE 1 — a KWD 3.000 charge (design §5.1/§5.2). This is the
 * ground-truth concatenation Tap signs: each field is `x_<name>`-labelled, joined
 * with NO separator, and — the trap — the amount is decimal-formatted to KWD's
 * 3-decimal ISO-4217 scale (`x_amount3.000`, NOT `x_amount3`). transaction.created
 * is copied VERBATIM.
 */
const TAP_KWD_WORKED_EXAMPLE_CONCAT =
    'x_idchg_TS02A0920231316Vi1o2711486x_amount3.000x_currencyKWDx_gateway_referencegw_ref_1x_payment_referencepay_ref_1x_statusCAPTUREDx_created1662544525491';

/**
 * WORKED EXAMPLE 2 — a SAR 2.00 charge with an EMPTY gateway_reference. Locks (a)
 * SAR's 2-decimal formatting (`x_amount2.00`) and (b) that the empty
 * `x_gateway_reference` LABEL is retained with an empty value (dropping it rejects
 * every real webhook).
 */
const TAP_SAR_WORKED_EXAMPLE_CONCAT =
    'x_idchg_TS07A4820231316Ab3c2712100x_amount2.00x_currencySARx_gateway_referencex_payment_referencepay_ref_2x_statusCAPTUREDx_created1662544600000';

/**
 * The KWD charge object whose fields reproduce worked example 1. The amount is a
 * JSON number (float) exactly as Tap decodes it — proving the driver formats
 * 3.0 → "3.000" rather than hashing the raw value.
 *
 * @return array<string, mixed>
 */
function tapKwdWorkedExampleObject(): array
{
    return [
        'id' => 'chg_TS02A0920231316Vi1o2711486',
        'amount' => 3.0,
        'currency' => 'KWD',
        'reference' => ['gateway' => 'gw_ref_1', 'payment' => 'pay_ref_1'],
        'status' => 'CAPTURED',
        'transaction' => ['created' => '1662544525491'],
    ];
}

/**
 * The SAR charge object reproducing worked example 2 (empty gateway_reference).
 *
 * @return array<string, mixed>
 */
function tapSarWorkedExampleObject(): array
{
    return [
        'id' => 'chg_TS07A4820231316Ab3c2712100',
        'amount' => 2.0,
        'currency' => 'SAR',
        'reference' => ['gateway' => '', 'payment' => 'pay_ref_2'],
        'status' => 'CAPTURED',
        'transaction' => ['created' => '1662544600000'],
    ];
}

beforeEach(function (): void {
    $this->hash = new TapHashstring(TAP_SECRET_KEY);
});

it('builds the documented KWD worked-example concatenation (amount formatted to 3 decimals)', function (): void {
    expect($this->hash->concatenate(tapKwdWorkedExampleObject()))
        ->toBe(TAP_KWD_WORKED_EXAMPLE_CONCAT)
        // The trap: the raw amount 3.0 becomes the 3-decimal string.
        ->toContain('x_amount3.000');
});

it('builds the documented SAR worked-example concatenation (2 decimals + empty gateway_reference label)', function (): void {
    expect($this->hash->concatenate(tapSarWorkedExampleObject()))
        ->toBe(TAP_SAR_WORKED_EXAMPLE_CONCAT)
        ->toContain('x_amount2.00')
        // The empty gateway_reference LABEL is retained (value empty).
        ->toContain('x_gateway_referencex_payment_reference');
});

it('formats the amount to the currency ISO-4217 scale regardless of the raw JSON shape', function (mixed $raw): void {
    // int 3, float 3.0, string "3", "3.0", "3.000" — all KWD 3 → x_amount3.000.
    $object = tapKwdWorkedExampleObject();
    $object['amount'] = $raw;

    expect($this->hash->concatenate($object))->toContain('x_amount3.000');
})->with([
    'int' => [3],
    'float' => [3.0],
    'bare string' => ['3'],
    'one-decimal string' => ['3.0'],
    'exact-scale string' => ['3.000'],
]);

it('applies 3-decimal scale to KWD/BHD/OMR/JOD and 2-decimal to the majors', function (string $currency, string $expectedAmount): void {
    $object = tapKwdWorkedExampleObject();
    $object['currency'] = $currency;
    $object['amount'] = 5;

    expect($this->hash->concatenate($object))->toContain('x_amount'.$expectedAmount);
})->with([
    'KWD' => ['KWD', '5.000'],
    'BHD' => ['BHD', '5.000'],
    'OMR' => ['OMR', '5.000'],
    'JOD' => ['JOD', '5.000'],
    'AED' => ['AED', '5.00'],
    'SAR' => ['SAR', '5.00'],
    'QAR' => ['QAR', '5.00'],
    'USD' => ['USD', '5.00'],
    'EGP' => ['EGP', '5.00'],
]);

it('copies transaction.created verbatim into the concatenation', function (): void {
    $object = tapKwdWorkedExampleObject();
    $object['transaction']['created'] = '1699999999123';

    expect($this->hash->concatenate($object))->toContain('x_created1699999999123');
});

it('computes an HMAC-SHA256 HEX digest matching the reference implementation', function (): void {
    $expected = hash_hmac('sha256', TAP_KWD_WORKED_EXAMPLE_CONCAT, TAP_SECRET_KEY);

    expect($this->hash->compute(TAP_KWD_WORKED_EXAMPLE_CONCAT))
        ->toBe($expected)
        ->toMatch('/^[0-9a-f]{64}$/'); // sha256 hex — 64 chars, no binary
});

it('signs an object into a valid hashstring the parser can verify', function (): void {
    $signed = $this->hash->sign(tapKwdWorkedExampleObject());

    expect($signed)->toBe(hash_hmac('sha256', TAP_KWD_WORKED_EXAMPLE_CONCAT, TAP_SECRET_KEY))
        ->and($this->hash->verifyObject(tapKwdWorkedExampleObject(), $signed))->toBeTrue()
        ->and($this->hash->verify(TAP_KWD_WORKED_EXAMPLE_CONCAT, $signed))->toBeTrue();
});

it('rejects a tampered amount via hash_equals (constant-time comparison, never ===)', function (): void {
    // verify() is a timing-safe hash_equals check — it does not leak the digest
    // byte-by-byte. An attacker inflating the amount recomputes to a different
    // digest and is rejected.
    $signed = $this->hash->sign(tapKwdWorkedExampleObject());

    $tampered = tapKwdWorkedExampleObject();
    $tampered['amount'] = 999.0; // attacker inflates the charge amount

    expect($this->hash->verifyObject($tampered, $signed))->toBeFalse();
});

it('rejects a hashstring signed with a different secret key', function (): void {
    $signedElsewhere = (new TapHashstring('sk_test_OTHERSECRET'))->sign(tapKwdWorkedExampleObject());

    expect($this->hash->verifyObject(tapKwdWorkedExampleObject(), $signedElsewhere))->toBeFalse();
});

it('rejects an empty and a malformed hashstring', function (): void {
    expect($this->hash->verify(TAP_KWD_WORKED_EXAMPLE_CONCAT, ''))->toBeFalse()
        ->and($this->hash->verify(TAP_KWD_WORKED_EXAMPLE_CONCAT, 'not-a-real-digest'))->toBeFalse();
});

it('keeps the empty gateway_reference label so a real webhook still verifies', function (): void {
    // Regression guard: a naive verifier that DROPS the empty gateway_reference
    // label would compute a different string and reject every real callback.
    $signed = $this->hash->sign(tapSarWorkedExampleObject());
    $naiveWrong = str_replace('x_gateway_referencex_payment_reference', 'x_payment_reference', TAP_SAR_WORKED_EXAMPLE_CONCAT);

    expect($this->hash->verifyObject(tapSarWorkedExampleObject(), $signed))->toBeTrue()
        ->and($this->hash->verify($naiveWrong, $signed))->toBeFalse();
});
