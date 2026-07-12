<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tamara;

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;

/**
 * Maps Tamara's order status onto the package's canonical PaymentStatus
 * (design §4.1). Tamara has ONE status vocabulary (the order `status` field,
 * returned identically by GET /orders/{id}, the checkout response, and echoed by
 * the webhook signal), so this is ONE case-folded table — and, like
 * TabbyStatusMapper / MyFatoorahStatusMapper / PaymobStatusMapper / StripeStatusMapper,
 * it fails LOUD (UnmappedGatewayStatus) on anything unrecognized rather than
 * guessing: silently stranding a payment in the wrong state is worse than a fast,
 * visible failure.
 *
 * NORMALIZATION (design §4.1): Tamara's docs spell the multi-word statuses
 * inconsistently — the status enum uses underscores (`fully_captured`) but sample
 * payloads render them with spaces (`"fully captured"`), and casing varies. This
 * mapper normalizes to lowercase + whitespace→underscore in ONE place so BOTH
 * forms map to the same PaymentStatus.
 *
 * KEY LANDINGS (design §4.1):
 *  - `approved` → Processing (NOT a success state): the customer finished the
 *    hosted step but funds are NOT yet held — a server-side merchant `authorise`
 *    call is still pending (this Processing landing is exactly what the §3
 *    webhook-driven-authorise seam reacts to). RequiresAction is wrong (the
 *    customer already returned); the isSuccessful() states would LIE.
 *  - `authorised` → RequiresCapture (NOT Authorized): the manual-capture BNPL
 *    auth-hold is the enum's own "manual-capture auth held" state and the
 *    Paymob/Tabby vocabulary; both emit the same PaymentAuthorized event.
 *  - `partially_captured` / `updated` → RequiresCapture (SAME-STATE): the row stays
 *    capturable while captured_amount climbs / after a partial authorised-cancel.
 *  - `expired` → Expired: reachable from `new` (30-min abandon) AND from `approved`
 *    (the 72h not-authorised deadline) — the latter rides the one new
 *    processing→expired state-machine edge (design §4.3).
 *
 * `new` (initiation posture) is deliberately NOT in the table: on the
 * webhook/return/retrieve channels a `new` order carries no information the
 * initiation row does not already hold, so the PARSER 200-ignores it (returns
 * null) via isIgnorableStatus() BEFORE calling fromOrderStatus() — the Tabby
 * `created→null` precedent. `new` maps to Created ONLY at initiation, where the
 * gateway sets Created directly on the checkout GatewayResponse (design §8.2). If
 * fromOrderStatus() is ever reached with `new` it throws — the package never
 * guesses.
 */
final class TamaraStatusMapper
{
    /**
     * Map a Tamara order `status` string (from GET /orders/{id} — the single
     * source of truth on every channel) to a PaymentStatus, case-folded and
     * whitespace-normalized.
     *
     * @param  array<string, mixed>  $context  Extra context for a loud failure.
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromOrderStatus(string $status, array $context = []): PaymentStatus
    {
        $raw = $this->normalize($status);

        return match ($raw) {
            'approved' => PaymentStatus::Processing,
            'authorised' => PaymentStatus::RequiresCapture,
            'partially_captured' => PaymentStatus::RequiresCapture,
            'fully_captured' => PaymentStatus::Succeeded,
            'partially_refunded' => PaymentStatus::PartiallyRefunded,
            'fully_refunded' => PaymentStatus::Refunded,
            'canceled' => PaymentStatus::Canceled,
            'updated' => PaymentStatus::RequiresCapture,
            'declined' => PaymentStatus::Failed,
            'expired' => PaymentStatus::Expired,
            default => throw UnmappedGatewayStatus::for('tamara', 'status='.$raw, $context),
        };
    }

    /**
     * Whether this order reports the ignorable `new` status — the one status the
     * parser 200-ignores (returns null for) instead of mapping and burning a dedupe
     * slot on noise (design §4.1, §6.1). Case-folded + whitespace-normalized here so
     * the fold discipline lives in ONE place; the parser calls this before
     * fromOrderStatus().
     */
    public function isIgnorableStatus(string $status): bool
    {
        return $this->normalize($status) === 'new';
    }

    /**
     * The lowercase, whitespace→underscore-folded status string — the single point
     * that reconciles Tamara's inconsistent spacing/casing (`"fully captured"` vs
     * `fully_captured`, `"FULLY_CAPTURED"`) so every documented form maps.
     */
    private function normalize(string $status): string
    {
        $trimmed = trim($status);

        if ($trimmed === '') {
            return '';
        }

        return (string) preg_replace('/\s+/', '_', strtolower($trimmed));
    }
}
