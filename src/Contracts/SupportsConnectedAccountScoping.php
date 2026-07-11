<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

/**
 * OPTIONAL side-interface (v2.0.0 Wave 4.1): a driver implements this when a
 * FOLLOW-UP op (capture / void / refund / retrieve) on a DIRECT-charge row must
 * replay the connected-account scope the original charge was created against —
 * i.e. the "acct_..." that rides as the Stripe-Account header on the PLATFORM
 * api_key so the follow-up reaches the PaymentIntent that lives ON the connected
 * account.
 *
 * The FROZEN GatewayDriver contract is UNTOUCHED — the scoping rides entirely on
 * this separate interface, instanceof-gated exactly like
 * Contracts\SupportsRefundManagement / SupportsConnectedAccounts /
 * ManagesCustomers. A driver that does NOT implement it degrades to the
 * platform-scoped primitives (no header) — the pre-Wave-4.1 behavior.
 *
 * ONE-SHOT, TRANSIENT semantics: forConnectedAccount() arms a scope that the
 * NEXT single capture / void / refund / retrieve call CONSUMES and CLEARS. An
 * implementing driver MUST reset the scope after one op — including when that op
 * throws — so a cached/singleton driver instance can never strand a previous
 * charge's scope onto an unrelated op. Callers therefore arm the scope
 * UNCONDITIONALLY (including with null) immediately before every follow-up op, so
 * a null scope explicitly clears any residue rather than relying on the prior op
 * having cleared it.
 *
 * The connected account is ALWAYS a header on the platform api_key — never a
 * swapped secret — so a seller scope can never leak platform credentials.
 */
interface SupportsConnectedAccountScoping
{
    /**
     * Arm the ONE-SHOT connected-account scope the NEXT capture / void / refund /
     * retrieve consumes then clears. Pass null to explicitly clear any residual
     * scope (the no-connect / platform path).
     */
    public function forConnectedAccount(?string $connectedAccountId): void;
}
