<?php

declare(strict_types=1);

use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\Tabby\TabbyWebhookVerifier;

const TABBY_WEBHOOK_HEADER = 'X-Tabby-Webhook-Secret';
const TABBY_WEBHOOK_VALUE = 'a-long-random-merchant-generated-secret-value';

/**
 * Laravel's Request::headers->all() lower-cases every key and wraps each value in
 * an array. The verifier must resolve the merchant-chosen title case-insensitively
 * over exactly that shape — so the fixtures below are lower-cased + array-wrapped.
 *
 * @return array<string, list<string>>
 */
function tabbyHeaderBag(string $value, string $name = 'x-tabby-webhook-secret'): array
{
    return [
        'content-type' => ['application/json'],
        $name => [$value],
    ];
}

beforeEach(function (): void {
    $this->verifier = new TabbyWebhookVerifier(TABBY_WEBHOOK_HEADER, TABBY_WEBHOOK_VALUE);
});

it('accepts a delivery whose header value exactly matches the configured secret', function (): void {
    $this->verifier->verify(tabbyHeaderBag(TABBY_WEBHOOK_VALUE));
})->throwsNoExceptions();

it('resolves the configured title case-insensitively over the lower-cased header bag', function (): void {
    // Configured title is mixed-case "X-Tabby-Webhook-Secret"; the bag key arrives
    // lower-cased "x-tabby-webhook-secret" — they must still match.
    $this->verifier->verify(tabbyHeaderBag(TABBY_WEBHOOK_VALUE, 'x-tabby-webhook-secret'));
})->throwsNoExceptions();

it('unwraps an array-wrapped header value (Laravel bag shape)', function (): void {
    // Explicit: the value is nested one level ([value]) as Laravel delivers it.
    $this->verifier->verify(['x-tabby-webhook-secret' => [TABBY_WEBHOOK_VALUE]]);
})->throwsNoExceptions();

it('fails CLOSED when the configured secret is empty (missing_webhook_secret)', function (): void {
    $verifier = new TabbyWebhookVerifier(TABBY_WEBHOOK_HEADER, '');

    // Even a delivery that "looks" verified must be rejected — hash_equals('', '')
    // would otherwise let a request with an empty/absent header slip through.
    expect(fn () => $verifier->verify(tabbyHeaderBag('')))
        ->toThrow(WebhookSignatureException::class, 'missing_webhook_secret');
});

it('fires the empty-secret guard BEFORE reading the header bag (ordering)', function (): void {
    $verifier = new TabbyWebhookVerifier(TABBY_WEBHOOK_HEADER, '');

    // A present, non-empty header must NOT downgrade the failure to
    // missing_signature / signature_mismatch — the misconfiguration guard wins.
    expect(fn () => $verifier->verify(tabbyHeaderBag('whatever-an-attacker-sends')))
        ->toThrow(WebhookSignatureException::class, 'missing_webhook_secret');
});

it('rejects a delivery with no matching header (missing_signature)', function (): void {
    expect(fn () => $this->verifier->verify(['content-type' => ['application/json']]))
        ->toThrow(WebhookSignatureException::class, 'missing_signature');
});

it('rejects a delivery whose header is present but empty (missing_signature)', function (): void {
    expect(fn () => $this->verifier->verify(tabbyHeaderBag('')))
        ->toThrow(WebhookSignatureException::class, 'missing_signature');
});

it('rejects the correct value carried under a different header name (missing_signature)', function (): void {
    // The value is right but the merchant-registered title is what authenticates —
    // a value under the wrong header name is not a signature.
    expect(fn () => $this->verifier->verify(['x-some-other-header' => [TABBY_WEBHOOK_VALUE]]))
        ->toThrow(WebhookSignatureException::class, 'missing_signature');
});

it('rejects a value mismatch (signature_mismatch)', function (): void {
    expect(fn () => $this->verifier->verify(tabbyHeaderBag('a-forged-or-stale-value')))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('is not fooled by a value that is a prefix of the configured secret', function (): void {
    // Guards against a naive non-constant-time / substring compare.
    expect(fn () => $this->verifier->verify(tabbyHeaderBag(substr(TABBY_WEBHOOK_VALUE, 0, 10))))
        ->toThrow(WebhookSignatureException::class, 'signature_mismatch');
});

it('carries the gateway name in the exception context', function (): void {
    try {
        $this->verifier->verify(tabbyHeaderBag('wrong'));
        $this->fail('expected a WebhookSignatureException');
    } catch (WebhookSignatureException $e) {
        expect($e->context())->toMatchArray(['gateway' => 'tabby']);
    }
});
