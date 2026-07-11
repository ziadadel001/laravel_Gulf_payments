<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;

/**
 * OPTIONAL side-interface (v2.0.0 Wave 2): a driver implements this when the
 * gateway supports SetupIntents — collecting and confirming a payment method
 * for future off-session use WITHOUT an immediate charge. This is what powers
 * the save_card flow.
 *
 * The FROZEN GatewayDriver contract is UNTOUCHED — SetupIntent support rides on
 * this separate interface, instanceof-gated exactly like the other side-
 * interfaces. An implementing driver SHOULD requireCapability(
 * Capability::SetupIntent) at the top of createSetupIntent().
 *
 * createSetupIntent() mirrors createIntent(): it returns a GatewayResponse whose
 * reference is the "seti_..." id and whose RedirectAction drives the SAME
 * client-confirm / redirect path as a PaymentIntent (ClientConfirm on a
 * client_secret, Redirect on a next_action redirect_to_url). The "seti_" is the
 * REFERENCE ROUND-TRIP anchor: a save_card payments row is keyed on it so the
 * setup_intent.* webhook is matched by findByReference(seti_).
 */
interface SupportsSetupIntents
{
    /**
     * Create a SetupIntent from the FlowContext (customer "cus_...", usage,
     * optional payment method, confirm flag, return_url, idempotency key).
     * Returns a GatewayResponse referencing the "seti_..." with its next action.
     */
    public function createSetupIntent(FlowContext $context): GatewayResponse;

    /**
     * Confirm a SetupIntent by its "seti_..." reference, optionally supplying a
     * "pm_..." payment method to confirm against.
     */
    public function confirmSetupIntent(string $setupIntentReference, ?string $paymentMethod = null): GatewayResponse;

    /**
     * Retrieve a SetupIntent by its "seti_..." reference (payment_method
     * expanded) so the harvested "pm_..." can feed VaultSync.
     */
    public function retrieveSetupIntent(string $setupIntentReference): GatewayResponse;
}
