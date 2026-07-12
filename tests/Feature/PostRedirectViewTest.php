<?php

declare(strict_types=1);

use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\ActionType;

/**
 * v2.9.0 — the gateway-AGNOSTIC `payments::post-redirect` view (the additive shared asset a
 * form-POST-redirect gateway needs, design §3.3). It renders ANY RedirectPost next-action as
 * an auto-submitting hidden-input form. APS is the first producer; the next form-POST PSP
 * reuses it. The values are ESCAPED (the XSS guard) even though they are our own signed fields.
 */
it('renders a RedirectPost action as an auto-submitting POST form with one hidden input per parameter', function (): void {
    $action = new RedirectAction(
        url: 'https://sbcheckout.payfort.com/FortAPI/paymentPage',
        method: 'POST',
        parameters: [
            'command' => 'PURCHASE',
            'amount' => '20000',
            'currency' => 'SAR',
            'signature' => 'abc123def456',
        ],
        type: ActionType::RedirectPost,
    );

    $html = view('payments::post-redirect', ['action' => $action])->render();

    expect($html)->toContain('method="POST"')
        ->and($html)->toContain('action="https://sbcheckout.payfort.com/FortAPI/paymentPage"')
        ->and($html)->toContain('name="command" value="PURCHASE"')
        ->and($html)->toContain('name="amount" value="20000"')
        ->and($html)->toContain('name="currency" value="SAR"')
        ->and($html)->toContain('name="signature" value="abc123def456"')
        // Auto-submit + the no-JavaScript fallback.
        ->and($html)->toContain('.submit()')
        ->and($html)->toContain('<noscript>');
});

it('HTML-escapes hostile parameter values (the XSS guard)', function (): void {
    $action = new RedirectAction(
        url: 'https://example.test/pay',
        method: 'POST',
        parameters: ['evil' => '"><script>alert(1)</script>'],
        type: ActionType::RedirectPost,
    );

    $html = view('payments::post-redirect', ['action' => $action])->render();

    expect($html)->not->toContain('<script>alert(1)</script>')
        ->and($html)->toContain('&lt;script&gt;');
});
