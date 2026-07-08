<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\Capability;

/**
 * THE frozen keystone contract (SPEC §4.1).
 *
 * A driver exposes orchestration PRIMITIVES, never business verbs. It never
 * owns purchase()/charge() — flows compose these primitives. A driver that
 * cannot perform a primitive returns supports() === false for the matching
 * capability; calling it anyway throws UnsupportedCapability.
 *
 * GatewayResponse always carries the normalized projection PLUS the untouched
 * raw payload — the contract is never lossy.
 */
interface GatewayDriver
{
    /**
     * Driver type machine name, e.g. "stripe".
     */
    public function name(): string;

    /**
     * Runtime capability check; flows validate against this at boot.
     */
    public function supports(Capability $capability): bool;

    // --- Orchestration primitives (a flow composes these) ---

    public function createIntent(FlowContext $ctx): GatewayResponse;

    public function createCheckoutSession(FlowContext $ctx): GatewayResponse;

    public function authorize(FlowContext $ctx): GatewayResponse;

    /**
     * Capture a held authorization. $amount null => full remaining authorized.
     */
    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse;

    /**
     * Release an uncaptured authorization.
     */
    public function void(string $gatewayReference): GatewayResponse;

    /**
     * Refund a captured payment. $amount null => full refund.
     */
    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse;

    /**
     * Source of truth for reconciliation / polling.
     */
    public function retrieve(string $gatewayReference): GatewayResponse;

    /**
     * Verify signature (throw WebhookSignatureException on failure) AND
     * normalize. Takes the raw body string + headers — never PSR-7 (a
     * single-read stream is empty after middleware touches the body).
     *
     * Returns null for a well-formed but irrelevant / unrecognized event.
     *
     * @param  array<string, mixed>  $headers
     */
    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent;
}
