<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Aps\ApsInstaller;
use Gulf\Payments\Gateways\Fawry\FawryInstaller;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahInstaller;
use Gulf\Payments\Gateways\Paymob\PaymobInstaller;
use Gulf\Payments\Gateways\PayPal\PayPalInstaller;
use Gulf\Payments\Gateways\PayTabs\PayTabsInstaller;
use Gulf\Payments\Gateways\Tabby\TabbyInstaller;
use Gulf\Payments\Gateways\Tamara\TamaraInstaller;
use Gulf\Payments\Gateways\Tap\TapInstaller;

/**
 * The LOW audit finding (dx): every opt-in gateway ships its config('payments.gateways.<key>')
 * block COMMENTED, and the gateway will not resolve until it is uncommented + a flow points at
 * it — but the install output never said so (and 4 config comments falsely claimed the installer
 * did it). Each opt-in installer now surfaces an ACTIVATE note as its FIRST post-install note.
 */
it('surfaces an ACTIVATE-the-gateway note (uncomment the config block) as the FIRST post-install note', function (string $class, string $key): void {
    $notes = (new $class)->postInstallNotes();

    expect($notes)->not->toBeEmpty()
        // The very first thing an operator reads is how to actually turn the gateway on.
        ->and($notes[0])->toContain('ACTIVATE THIS GATEWAY')
        ->and($notes[0])->toContain('uncomment')
        ->and($notes[0])->toContain("'{$key}'");
})->with([
    'paymob' => [PaymobInstaller::class, 'paymob'],
    'myfatoorah' => [MyFatoorahInstaller::class, 'myfatoorah'],
    'tabby' => [TabbyInstaller::class, 'tabby'],
    'tamara' => [TamaraInstaller::class, 'tamara'],
    'tap' => [TapInstaller::class, 'tap'],
    'paytabs' => [PayTabsInstaller::class, 'paytabs'],
    'aps' => [ApsInstaller::class, 'aps'],
    'fawry' => [FawryInstaller::class, 'fawry'],
    'paypal' => [PayPalInstaller::class, 'paypal'],
]);
