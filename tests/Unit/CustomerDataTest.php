<?php

declare(strict_types=1);

use Gulf\Payments\Data\Address;
use Gulf\Payments\Data\CustomerProfile;
use Gulf\Payments\Data\CustomerResult;
use Gulf\Payments\Data\PaymentMethodResult;

/**
 * The v2.0.0 Wave 2 customer/vault DTOs. Every field is nullable/optional (a
 * caller may create a bare customer and enrich it later); CustomerProfile has NO
 * required reference (a cus_ is minted by the gateway, which is why Data\Customer
 * stays byte-frozen) and PaymentMethodResult carries the card-detail projection
 * that closes the v1 vault-null caveat.
 */
it('constructs a bare CustomerProfile with all-nullable defaults', function (): void {
    $profile = new CustomerProfile;

    expect($profile->email)->toBeNull()
        ->and($profile->name)->toBeNull()
        ->and($profile->phone)->toBeNull()
        ->and($profile->address)->toBeNull()
        ->and($profile->shippingAddress)->toBeNull()
        ->and($profile->shippingName)->toBeNull()
        ->and($profile->shippingPhone)->toBeNull()
        ->and($profile->preferredLocales)->toBe([])
        ->and($profile->defaultPaymentMethod)->toBeNull()
        ->and($profile->metadata)->toBe([]);
});

it('carries a full CustomerProfile including billing + shipping addresses', function (): void {
    $billing = new Address(line1: '1 Main St', city: 'Kuwait City', country: 'KW');
    $shipping = new Address(line1: '2 Side St', postalCode: '13001', country: 'KW');

    $profile = new CustomerProfile(
        email: 'a@example.test',
        name: 'Amina',
        phone: '+96500000000',
        address: $billing,
        shippingAddress: $shipping,
        shippingName: 'Amina Ship',
        shippingPhone: '+96511111111',
        preferredLocales: ['ar', 'en'],
        defaultPaymentMethod: 'pm_default',
        metadata: ['tier' => 'gold'],
    );

    expect($profile->email)->toBe('a@example.test')
        ->and($profile->address)->toBe($billing)
        ->and($profile->address->line1)->toBe('1 Main St')
        ->and($profile->address->country)->toBe('KW')
        ->and($profile->shippingAddress->postalCode)->toBe('13001')
        ->and($profile->shippingName)->toBe('Amina Ship')
        ->and($profile->preferredLocales)->toBe(['ar', 'en'])
        ->and($profile->defaultPaymentMethod)->toBe('pm_default')
        ->and($profile->metadata)->toBe(['tier' => 'gold']);
});

it('projects a CustomerResult including the deleted projection', function (): void {
    $ok = new CustomerResult(reference: 'cus_1', email: 'a@example.test', name: 'A', phone: '+1', defaultPaymentMethod: 'pm_1', raw: ['id' => 'cus_1']);
    $deleted = new CustomerResult(reference: 'cus_2', deleted: true);

    expect($ok->reference)->toBe('cus_1')
        ->and($ok->email)->toBe('a@example.test')
        ->and($ok->defaultPaymentMethod)->toBe('pm_1')
        ->and($ok->deleted)->toBeFalse()
        ->and($ok->raw)->toBe(['id' => 'cus_1'])
        ->and($deleted->deleted)->toBeTrue()
        ->and($deleted->email)->toBeNull();
});

it('projects a PaymentMethodResult with the vault-null-closing card detail', function (): void {
    $pm = new PaymentMethodResult(
        reference: 'pm_1',
        type: 'card',
        brand: 'visa',
        last4: '4242',
        expMonth: 12,
        expYear: 2030,
        fingerprint: 'fp_abc',
        customerReference: 'cus_1',
        isDefault: true,
        raw: ['id' => 'pm_1'],
    );

    expect($pm->reference)->toBe('pm_1')
        ->and($pm->type)->toBe('card')
        ->and($pm->brand)->toBe('visa')
        ->and($pm->last4)->toBe('4242')
        ->and($pm->expMonth)->toBe(12)
        ->and($pm->expYear)->toBe(2030)
        ->and($pm->fingerprint)->toBe('fp_abc')
        ->and($pm->customerReference)->toBe('cus_1')
        ->and($pm->isDefault)->toBeTrue();
});

it('defaults a detached PaymentMethodResult to a null customer + non-default', function (): void {
    $pm = new PaymentMethodResult(reference: 'pm_9', type: 'card');

    expect($pm->customerReference)->toBeNull()
        ->and($pm->isDefault)->toBeFalse()
        ->and($pm->brand)->toBeNull()
        ->and($pm->raw)->toBe([]);
});

it('constructs a bare Address with all-nullable defaults', function (): void {
    $address = new Address;

    expect($address->line1)->toBeNull()
        ->and($address->line2)->toBeNull()
        ->and($address->city)->toBeNull()
        ->and($address->state)->toBeNull()
        ->and($address->postalCode)->toBeNull()
        ->and($address->country)->toBeNull();
});
