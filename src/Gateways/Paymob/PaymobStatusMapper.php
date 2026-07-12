<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Paymob;

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;

/**
 * Maps Paymob's callback vocabulary onto the package's canonical PaymentStatus
 * (DESIGN §3). Paymob has NO status string on a transaction callback — status is
 * a boolean tuple (success/pending/is_auth/is_capture/is_refunded/is_voided).
 * The mapping is deterministic and, like StripeStatusMapper, fails LOUD
 * (UnmappedGatewayStatus) on a tuple it cannot resolve rather than guessing.
 *
 * Precedence (DESIGN §3, all inputs HMAC-covered upstream):
 *   pending                         → Processing
 *   success && is_voided            → Canceled
 *   success && is_refunded          → Refunded   (ledger decides PartiallyRefunded)
 *   success && is_auth && !is_capture → RequiresCapture  (the auth-hold landing)
 *   success                         → Succeeded  (standalone payment or capture confirm)
 *   !success && !pending            → Failed
 *
 * The one impossible tuple is `success && pending`: a settled transaction cannot
 * also be pending. Rather than let the pending-row silently swallow it, that
 * contradiction throws UnmappedGatewayStatus — which is exactly the conformance
 * kit's "unknown native status" probe (DESIGN §8). In every REAL callback a
 * pending transaction reports success=false, so the top row ("pending →
 * Processing") holds for all genuine data.
 */
final class PaymobStatusMapper
{
    /**
     * Map a transaction-callback boolean tuple to a PaymentStatus.
     *
     * @param  array<string, mixed>  $context
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromCallback(
        bool $success,
        bool $pending,
        bool $isAuth,
        bool $isCapture,
        bool $isRefunded,
        bool $isVoided,
        array $context = [],
    ): PaymentStatus {
        // Contradiction: a successful transaction cannot also be pending. This is
        // the loud "unknown tuple" failure the conformance kit exercises.
        if ($success && $pending) {
            throw UnmappedGatewayStatus::for(
                'paymob',
                $this->describe($success, $pending, $isAuth, $isCapture, $isRefunded, $isVoided),
                $context,
            );
        }

        if ($pending) {
            return PaymentStatus::Processing;
        }

        if ($success && $isVoided) {
            return PaymentStatus::Canceled;
        }

        if ($success && $isRefunded) {
            return PaymentStatus::Refunded;
        }

        if ($success && $isAuth && ! $isCapture) {
            return PaymentStatus::RequiresCapture;
        }

        if ($success) {
            return PaymentStatus::Succeeded;
        }

        // !success && !pending
        return PaymentStatus::Failed;
    }

    /**
     * Map the Intention create-response status (RESEARCH §2a: `status: "intended"`)
     * to a PaymentStatus. Only the create shape is mapped here; unknown → throw.
     *
     * @param  array<string, mixed>  $context
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromIntentionStatus(string $status, array $context = []): PaymentStatus
    {
        return match ($status) {
            'intended' => PaymentStatus::Created,
            default => throw UnmappedGatewayStatus::for('paymob', $status, $context),
        };
    }

    private function describe(
        bool $success,
        bool $pending,
        bool $isAuth,
        bool $isCapture,
        bool $isRefunded,
        bool $isVoided,
    ): string {
        return sprintf(
            'success=%s,pending=%s,is_auth=%s,is_capture=%s,is_refunded=%s,is_voided=%s',
            $success ? 'true' : 'false',
            $pending ? 'true' : 'false',
            $isAuth ? 'true' : 'false',
            $isCapture ? 'true' : 'false',
            $isRefunded ? 'true' : 'false',
            $isVoided ? 'true' : 'false',
        );
    }
}
