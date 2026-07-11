<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

use Gulf\Payments\Data\AccountLink;
use Gulf\Payments\Data\AccountLinkRequest;
use Gulf\Payments\Data\ConnectAccountQuery;
use Gulf\Payments\Data\ConnectAccountRequest;
use Gulf\Payments\Data\ConnectAccountUpdate;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Exceptions\WebhookSignatureException;

/**
 * OPTIONAL side-interface (v2.0.0 Wave 3): a driver implements this when the
 * gateway exposes first-class connected accounts — onboarding/CRUD
 * (create / retrieve / update / delete / reject / list), hosted onboarding +
 * login links, and a SEPARATE connect webhook stream — beyond the frozen
 * GatewayDriver surface.
 *
 * The FROZEN GatewayDriver contract is UNTOUCHED — the connect surface rides
 * entirely on this separate interface, instanceof-gated exactly like
 * Contracts\SupportsRefundManagement / ManagesCustomers /
 * SupportsReturnConfirmation. An implementing driver SHOULD
 * requireCapability(Capability::ConnectedAccounts) at the top of each op so a
 * driver that offers the interface but disclaims the capability fails loudly
 * rather than silently.
 *
 * PLATFORM-KEY in Wave 3: every account op is issued with the platform key and NO
 * Stripe-Account header (charge-model / on-behalf-of scoping is Wave 4). The CRUD
 * ops return the lossless Data\GatewayResponse envelope (the ConnectManager
 * surface re-projects them into Data\ConnectedAccount); the link ops return the
 * transient, never-persisted Data\AccountLink.
 *
 * parseConnectWebhook is the connect-stream counterpart to the frozen
 * parseWebhook: it verifies against the SEPARATE connect signing secret (NOT the
 * main webhook secret) and, on success, sets NormalizedEvent.connectedAccountId
 * from the event's top-level 'account' field. It is the ONLY producer of a
 * non-null connectedAccountId, which the ingress uses to compose the acct-prefixed
 * dedupe key.
 */
interface SupportsConnectedAccounts
{
    /**
     * Create a connected account from a ConnectAccountRequest. Returns the
     * lossless envelope carrying the minted "acct_..." account.
     */
    public function createAccount(ConnectAccountRequest $request): GatewayResponse;

    /**
     * Retrieve a single connected account by its "acct_..." reference.
     */
    public function retrieveAccount(string $accountReference): GatewayResponse;

    /**
     * Update a connected account's mutable fields (ConnectAccountUpdate omits any
     * null field from the call). Returns the refreshed account envelope.
     */
    public function updateAccount(string $accountReference, ConnectAccountUpdate $update): GatewayResponse;

    /**
     * Delete a connected account by its "acct_..." reference.
     */
    public function deleteAccount(string $accountReference): GatewayResponse;

    /**
     * Reject a connected account with a Stripe-allowed reason
     * (fraud / terms_of_service / other — validated at the manager layer).
     */
    public function rejectAccount(string $accountReference, string $reason): GatewayResponse;

    /**
     * List connected accounts matching the query. Returns the lossless envelope
     * whose raw payload carries the account page (the manager re-wraps it).
     */
    public function listAccounts(ConnectAccountQuery $query): GatewayResponse;

    /**
     * Mint a single-use, short-lived hosted onboarding/update link. The result is
     * NEVER persisted.
     */
    public function createAccountLink(AccountLinkRequest $request): AccountLink;

    /**
     * Mint a single-use login link to the Express dashboard for the given
     * "acct_..." reference. The result is NEVER persisted.
     */
    public function createLoginLink(string $accountReference): AccountLink;

    /**
     * Verify + parse a CONNECT webhook against the SEPARATE connect signing
     * secret (never the main webhook secret). On success returns a NormalizedEvent
     * whose trailing $connectedAccountId is set from the event's top-level
     * 'account' field.
     *
     * FU-2 (Wave 3 followup): this mirrors parseWebhook's contract exactly.
     * VERIFICATION FAILURE (bad signature / timestamp / payload) MUST throw
     * WebhookSignatureException — the ingress translates it to a 400. null is
     * returned ONLY for a well-formed, verified, but unrecognized/irrelevant event
     * (e.g. a noise account.* subtype the ingress does not side-branch), which the
     * ingress 200-ignores. Never conflate the two.
     *
     * @param  array<string, mixed>  $headers
     *
     * @throws WebhookSignatureException
     */
    public function parseConnectWebhook(string $payload, array $headers): ?NormalizedEvent;
}
