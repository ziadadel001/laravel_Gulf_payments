<?php

declare(strict_types=1);

use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Flows\SaveCardFlow;

/**
 * SaveCardFlow's self-describing param schema (DescribesParams) and the
 * capability contract that gates it at boot. The flow moves NO money — it
 * declares SetupIntent (gates the flow) + OffSession (the whole point of
 * save_card is a stored-for-later card).
 */
it('names itself save_card', function (): void {
    expect(SaveCardFlow::name())->toBe('save_card');
});

it('describes usage/confirmation/sca params with their defaults and allowed values', function (): void {
    $schema = (new SaveCardFlow)->describeParams();

    expect($schema->keys())->toBe(['usage', 'confirmation', 'sca']);

    $usage = $schema->get('usage');
    expect($usage)->not->toBeNull()
        ->and($usage->default)->toBe('off_session')
        ->and($usage->allowed)->toBe(['off_session', 'on_session']);

    $confirmation = $schema->get('confirmation');
    expect($confirmation->default)->toBe('automatic')
        ->and($confirmation->allowed)->toBe(['automatic', 'manual']);

    $sca = $schema->get('sca');
    expect($sca->default)->toBe('required')
        ->and($sca->allowed)->toBe(['required', 'any']);
});

it('requires the SetupIntent + OffSession capabilities', function (): void {
    $required = (new SaveCardFlow)->requiredCapabilities();

    expect($required)->toContain(Capability::SetupIntent)
        ->and($required)->toContain(Capability::OffSession);
});
