<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

use Gulf\Payments\Enums\PaymentStatus;

/**
 * A gateway webhook normalized into the package's canonical vocabulary.
 *
 * The state machine uses $occurredAt (the gateway's own timestamp) as the
 * monotonic guard against out-of-order delivery, and $eventId as the dedupe
 * key. $gatewayReference is normalized to the primary reference the ledger
 * keys on (e.g. a Stripe "pi_..." even when the event body was a charge).
 *
 * CONTRACT: $eventId MUST be deterministic and unique-per-logical-event — the
 * same logical event redelivered must carry the SAME id (so the dedupe unique
 * index collapses it), and two distinct logical events must carry DIFFERENT ids.
 * A gateway with a native stable event id (Capability::NativeEventDedup) should
 * pass it through verbatim; one without should synthesize a deterministic id
 * (see Support\EventDedup). This signature is frozen — the constraint is a
 * documentation-only guarantee, not a new parameter.
 *
 * FROZEN-SIGNATURE ADDENDUM (ratified, v2.0.0 Wave 3): this constructor may grow
 * ONLY by appending TRAILING, DEFAULT-VALUED parameters, so every existing
 * construction keeps compiling unchanged (it simply omits the new tail). This is
 * the sole sanctioned way the frozen signature evolves — never reorder, retype,
 * or remove a parameter, and never insert one before an existing one. The Wave-3
 * trailing addition is $connectedAccountId (default null): non-null ONLY for an
 * event parsed off the SEPARATE connect webhook stream
 * (Contracts\SupportsConnectedAccounts::parseConnectWebhook, sourced from the
 * event's top-level 'account'); null for every platform/main-stream event. It is
 * read directly via the promoted public property ($event->connectedAccountId) and
 * feeds the acct-prefixed dedupe key in the connect ingress.
 *
 * FROZEN-SIGNATURE ADDENDUM (ratified, v2.2.0 Paymob): the trailing addition
 * $alternateReferences (default []) carries EXTRA correlation keys the ingress may
 * match a row by when the canonical $gatewayReference misses — the same
 * re-key-on-first-confirmation mechanism that upgrades a Stripe cs_ row to its pi_,
 * generalized. It exists because a gateway can hand the row's creation-time key
 * and its confirmation-time key on DIFFERENT axes: Paymob keys the row on the
 * order id at initiation but the callback's canonical reference is the transaction
 * id, so the parser emits [(string) order.id, merchant_order_id?] here so
 * WebhookController::ingest() can locate the order-id row and upgrade it order-id →
 * txn-id. EVERY existing driver omits this tail → [] → the alternate-reference
 * fallback loop never runs → byte-identical ingress (the Stripe sessionReference
 * fallback beside it is untouched). Read directly via the promoted public property
 * ($event->alternateReferences).
 */
final readonly class NormalizedEvent
{
    /**
     * @param  array<string, mixed>  $raw
     * @param  list<string>  $alternateReferences
     */
    public function __construct(
        public string $eventId,
        public string $type,
        public string $gatewayReference,
        public PaymentStatus $status,
        public \DateTimeInterface $occurredAt,
        public ?Money $amountAuthorized = null,
        public ?Money $amountCaptured = null,
        public ?Money $amountRefunded = null,
        public array $raw = [],
        public ?string $connectedAccountId = null,
        public array $alternateReferences = [],
    ) {}
}
