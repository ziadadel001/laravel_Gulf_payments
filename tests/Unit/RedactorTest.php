<?php

declare(strict_types=1);

use Gulf\Payments\Support\Redactor;

beforeEach(function (): void {
    $this->redactor = new Redactor;
});

it('masks the value of top-level sensitive keys', function (): void {
    $out = $this->redactor->redact([
        'card' => '4242424242424242',
        'cvc' => '123',
        'secret' => 'sk_live_abc',
        'client_secret' => 'pi_123_secret_xyz',
        'authorization' => 'Bearer token',
        'amount' => 1000,
        'currency' => 'USD',
    ]);

    expect($out['card'])->toBe(Redactor::MASK)
        ->and($out['cvc'])->toBe(Redactor::MASK)
        ->and($out['secret'])->toBe(Redactor::MASK)
        ->and($out['client_secret'])->toBe(Redactor::MASK)
        ->and($out['authorization'])->toBe(Redactor::MASK)
        ->and($out['amount'])->toBe(1000)
        ->and($out['currency'])->toBe('USD');
});

it('matches sensitive keys case-insensitively and as substrings', function (): void {
    $out = $this->redactor->redact([
        'CardNumber' => '4242',
        'api_key' => 'x',
        'stripe_token' => 'tok_1',
    ]);

    expect($out['CardNumber'])->toBe(Redactor::MASK)
        ->and($out['api_key'])->toBe(Redactor::MASK)
        ->and($out['stripe_token'])->toBe(Redactor::MASK);
});

it('recurses arbitrarily deep arrays', function (): void {
    $out = $this->redactor->redact([
        'payment' => [
            'source' => [
                'number' => '4242424242424242',
                'brand' => 'visa',
            ],
        ],
        'meta' => ['nested' => ['secret' => 'shh', 'ok' => 1]],
    ]);

    expect($out['payment']['source']['number'])->toBe(Redactor::MASK)
        ->and($out['payment']['source']['brand'])->toBe('visa')
        ->and($out['meta']['nested']['secret'])->toBe(Redactor::MASK)
        ->and($out['meta']['nested']['ok'])->toBe(1);
});

it('partially masks emails rather than hiding them entirely', function (): void {
    $out = $this->redactor->redact([
        'email' => 'jane.doe@example.com',
        'customer_email' => 'x@y.com',
        'bad_email' => 'not-an-email',
    ]);

    expect($out['email'])->toBe('j***@example.com')
        ->and($out['customer_email'])->toBe('x***@y.com')
        ->and($out['bad_email'])->toBe(Redactor::MASK);
});

it('leaves non-sensitive scalar values untouched', function (): void {
    $in = ['id' => 42, 'status' => 'succeeded', 'flag' => true, 'nothing' => null];

    expect($this->redactor->redact($in))->toBe($in);
});
