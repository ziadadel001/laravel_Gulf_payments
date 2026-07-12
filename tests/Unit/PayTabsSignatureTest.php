<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\PayTabs\PayTabsSignature;

/**
 * A fixed test Server Key — the secret for BOTH schemes (design §1, §5). The
 * digests below are computed against THIS key.
 */
const PAYTABS_SERVER_KEY = 'SBJNTESTKEY000000000000000000DZ';

/**
 * The exact RETURN pre-image the design §9 pins, rebuilt from the RESEARCH §4.3
 * verbatim field set: drop `signature`, array_filter() the empties
 * (acquirerMessage / acquirerRRN / token), ksort() by key, http_build_query()
 * with PHP defaults (RFC1738 — '#' → '%23', '@' → '%40'). A verifier that keeps
 * the empties, hashes the raw form body, or re-sorts fails this exact string.
 */
const PAYTABS_RETURN_PREIMAGE =
    'cartId=CART%231001&customerEmail=demo%40paytabs.com&respCode=G10046&respMessage=Authorised&respStatus=A&tranRef=TST2231101374414';

/**
 * hash_hmac('sha256', PAYTABS_RETURN_PREIMAGE, PAYTABS_SERVER_KEY) — byte-exact.
 */
const PAYTABS_RETURN_DIGEST = 'c2aa12a0e3acfd9f2b21e48cd1a14ed972ff659da422fd4e3d4aad741b27437e';

/**
 * A realistic raw callback/IPN body — with the spaces-after-colons a real HTTP
 * body carries. The raw-body scheme hashes THESE EXACT BYTES; a decode/re-encode
 * round-trip (which strips the whitespace) breaks the digest (the negative test).
 */
const PAYTABS_RAW_BODY =
    '{"tran_ref": "TST2231101374414", "tran_type": "Sale", "cart_id": "CART#1001", "cart_currency": "SAR", "cart_amount": "200.00", "payment_result": {"response_status": "A", "response_code": "G10046", "response_message": "Authorised"}}';

/**
 * hash_hmac('sha256', PAYTABS_RAW_BODY, PAYTABS_SERVER_KEY) — byte-exact.
 */
const PAYTABS_RAW_DIGEST = '28905fecf05a924684f70b2ed67ee2de9a0b6d2b35b5736d414a03ca5c984147';

/**
 * The RESEARCH §4.3 verbatim return field set (url-DECODED pairs, as they arrive
 * in $request->query() / the forwarded query). `signature` is a placeholder — the
 * builders drop it.
 *
 * @return array<string, mixed>
 */
function paytabsReturnFields(): array
{
    return [
        'acquirerMessage' => '',
        'acquirerRRN' => '',
        'cartId' => 'CART#1001',
        'customerEmail' => 'demo@paytabs.com',
        'respCode' => 'G10046',
        'respMessage' => 'Authorised',
        'respStatus' => 'A',
        'signature' => 'PLACEHOLDER_DROPPED',
        'token' => '',
        'tranRef' => 'TST2231101374414',
    ];
}

beforeEach(function (): void {
    $this->sig = new PayTabsSignature(PAYTABS_SERVER_KEY);
});

// ── Scheme 2: RETURN — the sorted-querystring pre-image (design §5.2) ──────────

it('rebuilds the byte-exact return pre-image (drop signature, filter empties, ksort, RFC1738)', function (): void {
    expect($this->sig->concatenateReturn(paytabsReturnFields()))->toBe(PAYTABS_RETURN_PREIMAGE);
});

it('computes the byte-exact return HMAC-SHA256 hex digest', function (): void {
    expect($this->sig->computeReturnFields(paytabsReturnFields()))
        ->toBe(PAYTABS_RETURN_DIGEST)
        ->toBe(hash_hmac('sha256', PAYTABS_RETURN_PREIMAGE, PAYTABS_SERVER_KEY))
        ->toMatch('/^[0-9a-f]{64}$/'); // sha256 hex
});

it('verifies a genuine return signature via hash_equals', function (): void {
    $signed = $this->sig->signReturnFields(paytabsReturnFields());

    expect($signed)->toBe(PAYTABS_RETURN_DIGEST)
        ->and($this->sig->verifyReturnFields(paytabsReturnFields(), $signed))->toBeTrue();
});

it('drops the string "0" as well as empties from the return pre-image (array_filter quirk, bug-compatible)', function (): void {
    // PayTabs' own sample uses array_filter() with the default falsy callback, so
    // '', null, 0 AND the string '0' are ALL excluded. This is pinned, not "fixed".
    $preimage = $this->sig->concatenateReturn([
        'keep' => 'value',
        'emptyString' => '',
        'zeroString' => '0',
        'signature' => 'x',
    ]);

    expect($preimage)->toBe('keep=value')
        ->not->toContain('zeroString')
        ->not->toContain('emptyString');
});

it('rejects a return signature made with a different server key', function (): void {
    $signedElsewhere = (new PayTabsSignature('OTHER_SERVER_KEY'))->signReturnFields(paytabsReturnFields());

    expect($this->sig->verifyReturnFields(paytabsReturnFields(), $signedElsewhere))->toBeFalse();
});

it('rejects a return with a tampered field', function (): void {
    $signed = $this->sig->signReturnFields(paytabsReturnFields());

    $tampered = paytabsReturnFields();
    $tampered['tranRef'] = 'TST_ATTACKER_SUBSTITUTED';

    expect($this->sig->verifyReturnFields($tampered, $signed))->toBeFalse();
});

it('rejects a return signature mismatch via hash_equals', function (): void {
    expect($this->sig->verifyReturnFields(paytabsReturnFields(), 'deadbeef'))->toBeFalse();
});

// ── Scheme 1: CALLBACK / IPN — hash the ENTIRE RAW BODY (design §5.1) ──────────

it('computes the byte-exact raw-body HMAC-SHA256 hex digest', function (): void {
    expect($this->sig->computeRawBody(PAYTABS_RAW_BODY))
        ->toBe(PAYTABS_RAW_DIGEST)
        ->toBe(hash_hmac('sha256', PAYTABS_RAW_BODY, PAYTABS_SERVER_KEY))
        ->toMatch('/^[0-9a-f]{64}$/');
});

it('verifies a genuine raw-body signature via hash_equals', function (): void {
    $signed = $this->sig->signRawBody(PAYTABS_RAW_BODY);

    expect($signed)->toBe(PAYTABS_RAW_DIGEST)
        ->and($this->sig->verifyRawBody(PAYTABS_RAW_BODY, $signed))->toBeTrue();
});

it('NEVER re-serializes: a decode + re-encode of the same body breaks the digest', function (): void {
    // json_encode(json_decode(...)) strips the spaces-after-colons the real body
    // carries → different bytes → different digest → the original signature no
    // longer verifies. This is the whole reason parseWebhook hands the RAW string.
    $reencoded = json_encode(json_decode(PAYTABS_RAW_BODY, true));

    expect($reencoded)->not->toBe(PAYTABS_RAW_BODY)
        ->and($this->sig->computeRawBody($reencoded))->not->toBe(PAYTABS_RAW_DIGEST)
        ->and($this->sig->verifyRawBody($reencoded, PAYTABS_RAW_DIGEST))->toBeFalse();
});

it('rejects a raw-body signature made with a different server key', function (): void {
    $signedElsewhere = (new PayTabsSignature('OTHER_SERVER_KEY'))->signRawBody(PAYTABS_RAW_BODY);

    expect($this->sig->verifyRawBody(PAYTABS_RAW_BODY, $signedElsewhere))->toBeFalse();
});

it('rejects a raw-body signature mismatch via hash_equals', function (): void {
    expect($this->sig->verifyRawBody(PAYTABS_RAW_BODY, 'not-the-digest'))->toBeFalse();
});

// ── Cross-scheme isolation (design §5.3): the two pre-images never collide ─────

it('produces DIFFERENT digests per channel — cross-scheme misuse cannot verify', function (): void {
    // The channels carry different pre-images, so a return signature never verifies
    // a raw body and vice-versa (using the wrong method on the wrong channel).
    expect($this->sig->computeRawBody(PAYTABS_RAW_BODY))
        ->not->toBe($this->sig->computeReturnFields(paytabsReturnFields()))
        ->and($this->sig->verifyRawBody(PAYTABS_RAW_BODY, PAYTABS_RETURN_DIGEST))->toBeFalse()
        ->and($this->sig->verifyReturnFields(paytabsReturnFields(), PAYTABS_RAW_DIGEST))->toBeFalse();
});
