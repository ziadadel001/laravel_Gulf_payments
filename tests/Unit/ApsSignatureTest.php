<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Aps\ApsSignature;

/**
 * The TWO phrases (design §5). The digests below are computed against THESE — the
 * REQUEST phrase signs outbound, the RESPONSE phrase verifies inbound, and they are
 * NEVER interchangeable.
 */
const APS_REQUEST_PHRASE = 'PASS';
const APS_RESPONSE_PHRASE = 'RESPONSEPASS';

/**
 * The concatenated CORE (phrase-less) of the APS-docs worked example (design §5.2):
 * alpha-sorted, `=`-joined, NO separators, `signature` omitted, empties dropped. The
 * both-ends phrase wrap is applied by digest(), not by concatenate().
 */
const APS_REQUEST_CORE =
    'access_code=SILgpo7pWbmzuURp2qriamount=1000command=PURCHASEcurrency=USDcustomer_email=test@gmail.comlanguage=enmerchant_identifier=MxvOupuGmerchant_reference=Test010';

/**
 * hash('sha256', PASS . APS_REQUEST_CORE . PASS) — the APS-docs worked-example vector,
 * INDEPENDENTLY RECOMPUTED this session (design §5.2). The whole driver's integrity
 * rests on this exact digest.
 */
const APS_REQUEST_DIGEST = '94c38afc7bdae0114fc8c740edf12416f22998241ce4b4ea70d5521233a2c882';

/**
 * A signed-feedback CORE (return / notification param family) and its RESPONSE-phrase
 * digest — hash('sha256', RESPONSEPASS . core . RESPONSEPASS).
 */
const APS_RESPONSE_CORE =
    'amount=1000command=PURCHASEcurrency=USDfort_id=149295435400084008merchant_reference=Test010response_code=14000response_message=Successstatus=14';

const APS_RESPONSE_DIGEST = '5fe6ac78a6df35593896c8019394e616694bc401425afd5e2c46313b0634dc43';

/**
 * The APS-docs worked-example field set (design §5.2). `signature` is a placeholder —
 * concatenate() self-excludes it.
 *
 * @return array<string, mixed>
 */
function apsRequestFields(): array
{
    return [
        'access_code' => 'SILgpo7pWbmzuURp2qri',
        'amount' => '1000',
        'command' => 'PURCHASE',
        'currency' => 'USD',
        'customer_email' => 'test@gmail.com',
        'language' => 'en',
        'merchant_identifier' => 'MxvOupuG',
        'merchant_reference' => 'Test010',
        'signature' => 'PLACEHOLDER_SELF_EXCLUDED',
    ];
}

/**
 * A signed-feedback param set (the return / notification family).
 *
 * @return array<string, mixed>
 */
function apsFeedbackFields(): array
{
    return [
        'amount' => '1000',
        'command' => 'PURCHASE',
        'currency' => 'USD',
        'fort_id' => '149295435400084008',
        'merchant_reference' => 'Test010',
        'response_code' => '14000',
        'response_message' => 'Success',
        'status' => '14',
        'signature' => 'PLACEHOLDER_SELF_EXCLUDED',
    ];
}

beforeEach(function (): void {
    $this->sig = new ApsSignature(APS_REQUEST_PHRASE, APS_RESPONSE_PHRASE);
});

// ── The worked example — REQUEST phrase (design §5.2, the make-or-break vector) ──

it('builds the byte-exact worked-example CORE (drop signature, drop empties, ksort, =-join, no separator)', function (): void {
    expect($this->sig->concatenate(apsRequestFields()))->toBe(APS_REQUEST_CORE);
});

it('locks the APS-docs worked-example digest for signRequest (94c38afc…)', function (): void {
    expect($this->sig->signRequest(apsRequestFields()))
        ->toBe(APS_REQUEST_DIGEST)
        // wrap the phrase at BOTH ends of the core, plain SHA-256 (NOT hmac):
        ->toBe(hash('sha256', APS_REQUEST_PHRASE.APS_REQUEST_CORE.APS_REQUEST_PHRASE))
        ->toMatch('/^[0-9a-f]{64}$/'); // lowercase sha256 hex
});

it('verifies a genuine request signature (via signResponse-style round-trip is NOT used here — requests are outbound only)', function (): void {
    // A request digest is what the driver SENDS; APS does not hand it back. We assert it
    // recomputes stably.
    expect($this->sig->signRequest(apsRequestFields()))->toBe($this->sig->signRequest(apsRequestFields()));
});

// ── The worked example — RESPONSE phrase (verifyResponse / signResponse) ─────────

it('locks the RESPONSE-phrase digest for signResponse', function (): void {
    expect($this->sig->signResponse(apsFeedbackFields()))
        ->toBe(APS_RESPONSE_DIGEST)
        ->toBe(hash('sha256', APS_RESPONSE_PHRASE.APS_RESPONSE_CORE.APS_RESPONSE_PHRASE))
        ->toMatch('/^[0-9a-f]{64}$/');
});

it('verifies a genuine feedback signature via hash_equals', function (): void {
    $signed = $this->sig->signResponse(apsFeedbackFields());

    expect($signed)->toBe(APS_RESPONSE_DIGEST)
        ->and($this->sig->verifyResponse(apsFeedbackFields(), $signed))->toBeTrue();
});

it('verifies case-INSENSITIVELY — an UPPERCASE received digest still verifies (hex-case pin §5.3)', function (): void {
    // APS's docs render the digest UPPERCASE; we emit lowercase and compare both sides
    // lower-cased before the constant-time hash_equals.
    expect($this->sig->verifyResponse(apsFeedbackFields(), strtoupper(APS_RESPONSE_DIGEST)))->toBeTrue()
        ->and($this->sig->verifyResponse(apsFeedbackFields(), '  '.strtoupper(APS_RESPONSE_DIGEST).'  '))->toBeTrue();
});

it('rejects a tampered feedback field', function (): void {
    $signed = $this->sig->signResponse(apsFeedbackFields());

    $tampered = apsFeedbackFields();
    $tampered['amount'] = '999999'; // attacker inflates the amount

    expect($this->sig->verifyResponse($tampered, $signed))->toBeFalse();
});

it('rejects a feedback signature mismatch via hash_equals', function (): void {
    expect($this->sig->verifyResponse(apsFeedbackFields(), 'deadbeef'))->toBeFalse();
});

// ── Two phrases, routed structurally: the CLASSIC crossed-phrase bug (design §5.4) ──

it('never lets a REQUEST-signed digest verify under verifyResponse (crossed-phrase misuse)', function (): void {
    // Sign the SAME fields with the request phrase, then try to verify as a response.
    $requestSigned = $this->sig->signRequest(apsFeedbackFields());

    expect($this->sig->verifyResponse(apsFeedbackFields(), $requestSigned))->toBeFalse();
});

it('produces DIFFERENT digests per phrase for the SAME fields — the phrases cannot collide', function (): void {
    expect($this->sig->signRequest(apsFeedbackFields()))
        ->not->toBe($this->sig->signResponse(apsFeedbackFields()));
});

it('rejects a feedback signed with a DIFFERENT response phrase (wrong secret)', function (): void {
    $signedElsewhere = (new ApsSignature('PASS', 'A_DIFFERENT_RESPONSE_PHRASE'))->signResponse(apsFeedbackFields());

    expect($this->sig->verifyResponse(apsFeedbackFields(), $signedElsewhere))->toBeFalse();
});

it('rejects the inbound feedback when the driver mistakenly signed it with the REQUEST phrase (the classic crossing)', function (): void {
    // The #1 APS bug: a caller signs an inbound-expected digest with the request phrase.
    // Because the two phrases differ, verifyResponse (response phrase) rejects it — the
    // crossing is caught, not silently accepted.
    $crossed = $this->sig->signRequest(apsFeedbackFields()); // request-phrase digest

    expect($crossed)->not->toBe($this->sig->signResponse(apsFeedbackFields()))
        ->and($this->sig->verifyResponse(apsFeedbackFields(), $crossed))->toBeFalse();
});

// ── The empty-filter + sort + self-exclude quirks (each test-locked, design §5.3) ──

it('self-excludes the `signature` field from the pre-image', function (): void {
    $withSignature = $this->sig->concatenate(['a' => '1', 'signature' => 'anything', 'b' => '2']);
    $withoutSignature = $this->sig->concatenate(['a' => '1', 'b' => '2']);

    expect($withSignature)->toBe($withoutSignature)
        ->not->toContain('signature');
});

it('drops null and "" but KEEPS the string "0" (strict null/empty filter — the INVERSE of PayTabs\' falsy drop)', function (): void {
    $core = $this->sig->concatenate([
        'keep' => 'value',
        'zeroString' => '0',   // KEPT — APS's rule is "null or empty", not PHP-falsy
        'emptyString' => '',   // dropped
        'nullValue' => null,   // dropped
    ]);

    expect($core)->toBe('keep=valuezeroString=0')
        ->toContain('zeroString=0')
        ->not->toContain('emptyString')
        ->not->toContain('nullValue');
});

it('excludes non-scalar values from the pre-image (APS has no nested fields)', function (): void {
    $core = $this->sig->concatenate([
        'scalar' => 'ok',
        'nested' => ['a' => 'b'],
        'obj' => new stdClass,
    ]);

    expect($core)->toBe('scalar=ok');
});

it('ksorts by NAME ascending (SORT_STRING) regardless of input order', function (): void {
    $outOfOrder = $this->sig->concatenate([
        'merchant_reference' => 'Test010',
        'command' => 'PURCHASE',
        'access_code' => 'AC',
        'amount' => '1000',
    ]);

    expect($outOfOrder)->toBe('access_code=ACamount=1000command=PURCHASEmerchant_reference=Test010');
});

it('supports the sha512 branch (config-selected, design §0.11)', function (): void {
    $sig512 = new ApsSignature(APS_REQUEST_PHRASE, APS_RESPONSE_PHRASE, 'sha512');

    expect($sig512->signRequest(apsRequestFields()))
        ->toBe(hash('sha512', APS_REQUEST_PHRASE.APS_REQUEST_CORE.APS_REQUEST_PHRASE))
        ->toMatch('/^[0-9a-f]{128}$/'); // sha512 hex
});

it('renders booleans defensively as true/false in the pre-image', function (): void {
    expect($this->sig->concatenate(['flag' => true, 'off' => false]))->toBe('flag=trueoff=false');
});
