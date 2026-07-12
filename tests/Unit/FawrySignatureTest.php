<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Gateways\Fawry\FawrySignature;

/**
 * The secure_key that suffixes every Fawry signature pre-image (design §5). The digests
 * below are computed against THIS key. Fawry SUFFIXES the secret into the hashed string
 * — it does NOT key an HMAC.
 */
const FAWRY_SIG_SECRET = 'testsecret';

/**
 * THE Notification V2 verify pre-image (design §5.3), verbatim from the portal and
 * INDEPENDENTLY RECOMPUTED this session: the bare field values concatenated in order with
 * NO separators, the empty paymentRefrenceNumber contributing an empty tail segment. Both
 * amounts are the 2dp form (20 → "20.00").
 */
const FAWRY_SIG_NOTIFICATION_PREIMAGE = '9634556789990d064204020.0020.00PAIDPayAtFawry';

/**
 * hash('sha256', FAWRY_SIG_NOTIFICATION_PREIMAGE . FAWRY_SIG_SECRET) — the make-or-break
 * vector. The whole driver's webhook integrity rests on this exact digest.
 */
const FAWRY_SIG_NOTIFICATION_DIGEST = '98fc7b38b7fea41bdea39da31020af8b85880f8645c7fd2702bfa2c47c8b9da4';

/**
 * The PROVABLY-DIFFERENT hmac twin: hash_hmac('sha256', preimage-sans-secret, secret).
 * Reaching for hash_hmac (the reflex from Tap/Paymob/PayTabs) rejects every real webhook.
 */
const FAWRY_SIG_NOTIFICATION_HMAC_TWIN = '86ae34c15d10dac5c2446469aba77776c404c58715f4c2afaa1423699a3afe50';

/**
 * The per-endpoint charge (refno/wallet) request signature vector (design §5.2-i):
 * sign(['770000017462','gp-1f2e3d4c','','PayAtFawry','250.00']) . 'testsecret'.
 */
const FAWRY_SIG_CHARGE_I_DIGEST = 'a0fb6c9492d9590f8318e27f1b319daf55a0fac7691b778a9d7f380aeb1c8c54';

/**
 * The Notification V2 worked-example body (design §5.3). paymentAmount/orderAmount are
 * raw JSON numbers (20) that amount2dp renders as "20.00"; paymentRefrenceNumber is empty
 * (the order-creation notification).
 *
 * @return array<string, mixed>
 */
function fawrySigNotificationBody(): array
{
    return [
        'fawryRefNumber' => '963455678',
        'merchantRefNumber' => '9990d0642040',
        'paymentAmount' => 20,
        'orderAmount' => 20,
        'orderStatus' => 'PAID',
        'paymentMethod' => 'PayAtFawry',
        'paymentRefrenceNumber' => '',
    ];
}

beforeEach(function (): void {
    $this->sig = new FawrySignature(FAWRY_SIG_SECRET);
});

// ── The algorithm: PLAIN secret-suffixed SHA-256, NOT HMAC (design §5.1) ─────────

it('signs an ordered segment list as plain SHA-256 with the secureKey SUFFIXED', function (): void {
    expect($this->sig->sign(['a', 'b', 'c']))
        ->toBe(hash('sha256', 'abc'.FAWRY_SIG_SECRET))
        ->toMatch('/^[0-9a-f]{64}$/');
});

it('concatenates bare VALUES with NO separators and NO labels', function (): void {
    // implode('', …) — the Paymob discipline. No '=', no '&', no field names.
    expect($this->sig->sign(['10.00', 'EGP', 'PAID']))
        ->toBe(hash('sha256', '10.00EGPPAID'.FAWRY_SIG_SECRET));
});

// ── THE Notification V2 worked example — the make-or-break vector (design §5.3) ──

it('builds the byte-exact Notification V2 pre-image (empty paymentRefrenceNumber kept as a tail segment)', function (): void {
    expect(implode('', $this->sig->notificationSegments(fawrySigNotificationBody())))
        ->toBe(FAWRY_SIG_NOTIFICATION_PREIMAGE);
});

it('locks the Notification V2 worked-example digest (98fc7b38…)', function (): void {
    expect($this->sig->signNotification(fawrySigNotificationBody()))
        ->toBe(FAWRY_SIG_NOTIFICATION_DIGEST)
        // plain SHA-256 of preimage . secret (NOT hmac):
        ->toBe(hash('sha256', FAWRY_SIG_NOTIFICATION_PREIMAGE.FAWRY_SIG_SECRET))
        ->toMatch('/^[0-9a-f]{64}$/');
});

it('verifies a genuine Notification V2 messageSignature via hash_equals', function (): void {
    $signed = $this->sig->signNotification(fawrySigNotificationBody());

    expect($signed)->toBe(FAWRY_SIG_NOTIFICATION_DIGEST)
        ->and($this->sig->verifyNotification(fawrySigNotificationBody(), $signed))->toBeTrue();
});

// ── THE #1 trap: hash_hmac is WRONG here — the negative assertion (design §5.3) ──

it('proves hash_hmac would be WRONG — the hmac twin differs from the plain suffixed digest', function (): void {
    $hmacTwin = hash_hmac('sha256', FAWRY_SIG_NOTIFICATION_PREIMAGE, FAWRY_SIG_SECRET);

    expect($hmacTwin)
        ->toBe(FAWRY_SIG_NOTIFICATION_HMAC_TWIN)
        ->not->toBe(FAWRY_SIG_NOTIFICATION_DIGEST)
        // and the signer must NEVER emit the hmac value:
        ->and($this->sig->signNotification(fawrySigNotificationBody()))->not->toBe($hmacTwin);
});

it('rejects an hmac-computed messageSignature (a naive verifier would accept it)', function (): void {
    expect($this->sig->verifyNotification(fawrySigNotificationBody(), FAWRY_SIG_NOTIFICATION_HMAC_TWIN))
        ->toBeFalse();
});

// ── The empty-paymentRefrenceNumber segment: kept-empty vs dropped vs placeholder ──

it('treats an ABSENT paymentRefrenceNumber identically to an empty one (segment kept empty, same bytes)', function (): void {
    $withEmpty = fawrySigNotificationBody();

    $withoutKey = $withEmpty;
    unset($withoutKey['paymentRefrenceNumber']); // dropped entirely → stringify null → ''

    expect($this->sig->signNotification($withoutKey))
        ->toBe($this->sig->signNotification($withEmpty))
        ->toBe(FAWRY_SIG_NOTIFICATION_DIGEST);
});

it('rejects a PLACEHOLDER paymentRefrenceNumber (a non-empty value changes the digest)', function (): void {
    $withPlaceholder = fawrySigNotificationBody();
    $withPlaceholder['paymentRefrenceNumber'] = 'NONE';

    expect($this->sig->signNotification($withPlaceholder))
        ->not->toBe(FAWRY_SIG_NOTIFICATION_DIGEST);
});

// ── The 2dp amount formatter (design §5.1, §6) ──────────────────────────────────

it('formats amounts to exactly 2 decimals from int, float, and string inputs', function (mixed $input, string $expected): void {
    expect($this->sig->amount2dp($input))->toBe($expected);
})->with([
    'int 20' => [20, '20.00'],
    'string "20"' => ['20', '20.00'],
    'float 20.0' => [20.0, '20.00'],
    'string "20.00"' => ['20.00', '20.00'],
    'string "10"' => ['10', '10.00'],
    'two-dp value' => ['580.55', '580.55'],
    'one-dp value' => ['20.5', '20.50'],
]);

it('is a DECIMAL formatter, not a minor-unit converter — 2000 is "2000.00", never "20.00"', function (): void {
    // The piaster-integer trap: a naive verifier that treats the amount as minor units
    // would turn 2000 into 20.00 and reject every real webhook.
    expect($this->sig->amount2dp(2000))->toBe('2000.00')
        ->and($this->sig->amount2dp('2000'))->toBe('2000.00');
});

it('drives the SAME 2dp formatter through the notification amounts (20 → 20.00 inside the hash)', function (): void {
    $body = fawrySigNotificationBody();
    $segments = $this->sig->notificationSegments($body);

    // segments[2] = paymentAmount(2dp), segments[3] = orderAmount(2dp)
    expect($segments[2])->toBe('20.00')
        ->and($segments[3])->toBe('20.00');
});

// ── The per-endpoint request signatures (design §5.2) ───────────────────────────

it('locks the charge (refno/wallet) request signature — §5.2-i (a0fb6c94…)', function (): void {
    // merchantCode, merchantRefNum, customerProfileId('' if none), paymentMethod, amount(2dp)
    $segments = ['770000017462', 'gp-1f2e3d4c', '', 'PayAtFawry', $this->sig->amount2dp('250')];

    expect($segments[4])->toBe('250.00')
        ->and($this->sig->sign($segments))
        ->toBe(FAWRY_SIG_CHARGE_I_DIGEST)
        ->toBe(hash('sha256', '770000017462gp-1f2e3d4cPayAtFawry250.00'.FAWRY_SIG_SECRET));
});

it('keeps the empty captureAmount segment on a FULL capture — §5.2-v (segment kept, not dropped)', function (): void {
    // Capture: merchantRefNum, captureAmount('' on full capture — kept), merchantCode
    $full = ['gp-1f2e3d4c', '', '770000017462'];
    $partial = ['gp-1f2e3d4c', $this->sig->amount2dp('100'), '770000017462'];

    expect($this->sig->sign($full))
        ->toBe(hash('sha256', 'gp-1f2e3d4c770000017462'.FAWRY_SIG_SECRET))
        // the empty segment is structurally present: a partial capture (non-empty) differs.
        ->not->toBe($this->sig->sign($partial));
});

// ── hash_equals discipline + fail-closed (design §5.1) ──────────────────────────

it('rejects a tampered field via hash_equals (verify → false)', function (): void {
    $signed = $this->sig->signNotification(fawrySigNotificationBody());

    $tampered = fawrySigNotificationBody();
    $tampered['orderAmount'] = 999999; // attacker inflates the amount

    expect($this->sig->verifyNotification($tampered, $signed))->toBeFalse();
});

it('rejects a plain mismatch and an empty expected digest', function (): void {
    expect($this->sig->verify(['a', 'b'], 'deadbeef'))->toBeFalse()
        ->and($this->sig->verify(['a', 'b'], ''))->toBeFalse();
});

it('FAILS CLOSED FIRST on an empty secureKey — sign() throws before hashing', function (): void {
    (new FawrySignature(''))->sign(['a', 'b']);
})->throws(GatewayConfigurationException::class);

it('carries the missing-secret reason in the thrown context', function (): void {
    try {
        (new FawrySignature(''))->sign(['a']);
        test()->fail('expected GatewayConfigurationException');
    } catch (GatewayConfigurationException $e) {
        expect($e->context())->toMatchArray(['gateway' => 'fawry', 'reason' => 'missing_secure_key']);
    }
});

it('short-circuits verify() to false on an empty expected digest even with an empty secureKey', function (): void {
    // expected === '' is rejected BEFORE sign() is reached, so no throw here.
    expect((new FawrySignature(''))->verify(['a'], ''))->toBeFalse();
});

it('recomputes a signature stably (deterministic)', function (): void {
    expect($this->sig->signNotification(fawrySigNotificationBody()))
        ->toBe($this->sig->signNotification(fawrySigNotificationBody()));
});
