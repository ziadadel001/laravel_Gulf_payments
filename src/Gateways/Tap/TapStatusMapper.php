<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tap;

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;

/**
 * Maps Tap's charge/authorize status vocabulary onto the package's canonical
 * PaymentStatus (design §3.5, §5). Tap uses one UPPERCASE status enum on both the
 * webhook and the REST retrieve (same object shape), so this is ONE case-folded
 * table — and, like TabbyStatusMapper / PaymobStatusMapper / StripeStatusMapper,
 * it fails LOUD (UnmappedGatewayStatus) on anything it does not recognize rather
 * than guessing a terminal state.
 *
 * ── The lifecycle table (design §3.5) ─────────────────────────────────────────
 *   CAPTURED                       → Succeeded        (charge success / full capture)
 *   AUTHORIZED                     → RequiresCapture  (the manual-capture auth hold)
 *   VOID / VOIDED                  → Canceled         (released hold)
 *   CANCELLED                      → Canceled
 *   ABANDONED / TIMEDOUT           → Expired          (hosted page abandoned / timed out)
 *   FAILED / DECLINED / RESTRICTED → Failed
 *
 * INITIATED (the pre-redirect state) is deliberately NOT in fromStatus()'s table:
 * a webhook/retrieve re-announcing INITIATED carries nothing the initiation row
 * does not already hold, so the PARSER 200-ignores it (returns null) via
 * isIgnorableStatus() BEFORE calling fromStatus() (design §5.4, the Tabby
 * `created→null` precedent). If fromStatus() is ever reached with INITIATED it
 * throws — the package never guesses. On the CREATE-response channel INITIATED
 * means "hosted page issued, awaiting redirect" and maps to Created via the
 * separate fromCreateResponse() axis.
 *
 * UNKNOWN (Tap's "indeterminate") is intentionally UNMAPPED → UnmappedGatewayStatus
 * (loud), routing it to the reconcile sweep to re-poll rather than guessing a
 * terminal (design §12, Open Decision 4).
 *
 * The AUTHORIZED landing is PaymentStatus::RequiresCapture, NOT Authorized (the
 * Paymob/Tabby manual-capture precedent — the enum's own docblock calls
 * RequiresCapture the "manual-capture auth held" state).
 */
final class TapStatusMapper
{
    /**
     * Map a webhook/retrieve object to a PaymentStatus off its `status` field,
     * case-folded. Delegates to fromStatus() — the parser calls this (design §5.4).
     *
     * @param  array<string, mixed>  $object  The Tap charge/authorize/refund object.
     * @param  array<string, mixed>  $context  Extra context for a loud failure.
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromObject(array $object, array $context = []): PaymentStatus
    {
        return $this->fromStatus((string) ($object['status'] ?? ''), $context);
    }

    /**
     * The core string → PaymentStatus mapper (case-folded). Public so the
     * conformance kit's native-status probe can call it directly. Handles the
     * lifecycle enum; INITIATED and UNKNOWN throw (design §3.5, §12).
     *
     * @param  array<string, mixed>  $context  Extra context for a loud failure.
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromStatus(string $status, array $context = []): PaymentStatus
    {
        $raw = $this->normalize($status);

        return match ($raw) {
            'CAPTURED' => PaymentStatus::Succeeded,
            'AUTHORIZED' => PaymentStatus::RequiresCapture,
            'VOID', 'VOIDED' => PaymentStatus::Canceled,
            'CANCELLED' => PaymentStatus::Canceled,
            'ABANDONED', 'TIMEDOUT' => PaymentStatus::Expired,
            'FAILED', 'DECLINED', 'RESTRICTED' => PaymentStatus::Failed,
            default => throw UnmappedGatewayStatus::for('tap', 'status='.$raw, $context),
        };
    }

    /**
     * Map the CREATE-response status of a charge/authorize (design §4.1) — a
     * DIFFERENT axis from the lifecycle status above. The gateway's
     * createCheckoutSession()/authorize() branch on this:
     *
     *   INITIATED  → Created         (hosted page issued; customer redirected)
     *   AUTHORIZED → RequiresCapture (a saved-source/no-3DS auth that completed inline)
     *   CAPTURED   → Succeeded       (a synchronous charge that completed inline)
     *   FAILED / DECLINED → Failed   (a clean synchronous decline — a 200, not a 4xx)
     *
     * Anything else throws LOUD rather than being guessed (the Tabby fromCreateSession
     * precedent).
     *
     * @param  array<string, mixed>  $context  Extra context for a loud failure.
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromCreateResponse(string $status, array $context = []): PaymentStatus
    {
        $raw = $this->normalize($status);

        return match ($raw) {
            'INITIATED' => PaymentStatus::Created,
            'AUTHORIZED' => PaymentStatus::RequiresCapture,
            'CAPTURED' => PaymentStatus::Succeeded,
            'FAILED', 'DECLINED' => PaymentStatus::Failed,
            default => throw UnmappedGatewayStatus::for('tap', 'create_status='.$raw, $context),
        };
    }

    /**
     * Whether this object reports the ignorable INITIATED transition — the one
     * status the webhook parser 200-ignores (returns null for) instead of mapping
     * and burning a dedupe slot on noise (design §5.4). Case-folded here so the
     * case-fold discipline lives in ONE place; the parser calls this before
     * fromObject().
     *
     * @param  array<string, mixed>  $object  The Tap charge/authorize object.
     */
    public function isIgnorableStatus(array $object): bool
    {
        return $this->normalize((string) ($object['status'] ?? '')) === 'INITIATED';
    }

    /**
     * The UPPERCASE, trimmed `status` string — the single case-fold point.
     */
    private function normalize(string $status): string
    {
        return strtoupper(trim($status));
    }
}
