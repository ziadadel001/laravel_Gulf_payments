<?php

declare(strict_types=1);

namespace Gulf\Payments;

use Gulf\Payments\Contracts\SupportsConnectedAccounts;
use Gulf\Payments\Data\AccountLink;
use Gulf\Payments\Data\AccountLinkRequest;
use Gulf\Payments\Data\ConnectAccountQuery;
use Gulf\Payments\Data\ConnectAccountRequest;
use Gulf\Payments\Data\ConnectAccountUpdate;
use Gulf\Payments\Data\ConnectedAccount;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Enums\AccountLinkType;
use Gulf\Payments\Enums\AccountType;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Models\PaymentConnectedAccount;
use Gulf\Payments\Services\ConnectedAccountSync;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * The v2.0.0 Wave 3 connected-account sub-manager behind Payments::connect().
 *
 *   Payments::connect()->createAccount($request);
 *   Payments::connect()->onboardingLink($ref, $refresh, $return);
 *   Payments::connect()->listAccounts($query);
 *
 * It is a THIN orchestration surface over the OPTIONAL
 * Contracts\SupportsConnectedAccounts side-interface (instanceof-gated +
 * Capability::ConnectedAccounts, the SupportsReturnConfirmation / ManagesCustomers
 * precedent) plus the Services\ConnectedAccountSync sole-writer service. The
 * driver layer speaks a lossless Data\GatewayResponse envelope (its raw() carries
 * the untouched Stripe Account object); this surface NEVER leaks it — every
 * account op is projected into a final Data\ConnectedAccount DTO (mapAccount()),
 * and listAccounts() returns an Illuminate\Support\Collection.
 *
 * SCOPE (Wave 3 — account lifecycle + links ONLY): create/retrieve/update/delete/
 * reject/list accounts, onboarding + login links, and a force-sync. Transfers,
 * payouts, and application-fee refunds are Waves 4/5 and are intentionally absent.
 *
 * WRITES route through Services\ConnectedAccountSync (the SOLE writer of
 * payment_connected_accounts) — the manager never touches the table directly, so
 * the model's after-commit events (ConnectedAccountCreated/Updated/Ready/
 * Restricted/Deauthorized) fire from a single place whether the write originated
 * on the API path (here) or the /connect webhook path. When the connected_accounts
 * module is off the sync no-ops the persistence, and read/mutation ops still return
 * a projected DTO from the live gateway response.
 *
 * PLATFORM-ONLY (v2.0.0 Wave 3): every op uses the platform key (no Stripe-Account
 * header); the default gateway is used throughout (a per-op gateway selector is a
 * later concern — the frozen Wave-3 surface takes none).
 */
final class ConnectManager
{
    // --- internals ----------------------------------------------------------

    /**
     * Stripe's allowed reject reasons (Fable change 3).
     *
     * @var list<string>
     */
    private const REJECT_REASONS = ['fraud', 'terms_of_service', 'other'];

    public function __construct(
        private readonly GatewayManager $gateways,
        private readonly ConnectedAccountSync $sync,
        private readonly SchemaFeatures $schema,
    ) {}

    /**
     * Create a connected account from a ConnectAccountRequest and persist the
     * local mirror (optionally owner-morphed). Returns the projected DTO.
     */
    public function createAccount(ConnectAccountRequest $request): ConnectedAccount
    {
        $response = $this->connectDriver()->createAccount($request);

        $this->sync->syncFromResponse(
            $this->gatewayName(),
            $response,
            $this->gateways->currentTenantId(),
            $request->owner,
        );

        return $this->mapAccount($response);
    }

    /**
     * Retrieve a connected account by its acct_ reference (a pure gateway read —
     * does NOT re-sync the local mirror; use syncAccount() for that).
     */
    public function retrieveAccount(string $accountRef): ConnectedAccount
    {
        return $this->mapAccount($this->connectDriver()->retrieveAccount($accountRef));
    }

    /**
     * Update a connected account and re-sync the local mirror.
     */
    public function updateAccount(string $accountRef, ConnectAccountUpdate $update): ConnectedAccount
    {
        $response = $this->connectDriver()->updateAccount($accountRef, $update);

        $this->sync->syncFromResponse($this->gatewayName(), $response, $this->gateways->currentTenantId());

        return $this->mapAccount($response);
    }

    /**
     * Delete a connected account on the gateway and mark the local mirror
     * deauthorized (a gateway delete does not always emit
     * account.application.deauthorized, so the mirror is flipped here too).
     * Returns true when the gateway reported the account deleted.
     */
    public function deleteAccount(string $accountRef): bool
    {
        $response = $this->connectDriver()->deleteAccount($accountRef);

        $this->sync->syncDeauthorized($this->gatewayName(), $accountRef, $this->gateways->currentTenantId());

        $deleted = $response->get('deleted');

        // Stripe's delete response carries deleted=true; treat a missing flag as
        // success since a non-2xx would already have thrown at the driver.
        return is_bool($deleted) ? $deleted : true;
    }

    /**
     * Reject a connected account with one of Stripe's allowed reasons and re-sync
     * the local mirror.
     *
     * Fable change 3: the reason is validated against Stripe's allowed set
     * {fraud, terms_of_service, other} at THIS manager layer, so an invalid reason
     * fails with a clear InvalidArgumentException before the gateway is called
     * rather than surfacing an opaque gateway error.
     */
    public function rejectAccount(string $accountRef, string $reason): ConnectedAccount
    {
        if (! in_array($reason, self::REJECT_REASONS, true)) {
            throw new InvalidArgumentException(
                "Invalid connected-account reject reason '{$reason}'. Allowed reasons: ".
                implode(', ', self::REJECT_REASONS).'.'
            );
        }

        $response = $this->connectDriver()->rejectAccount($accountRef, $reason);

        $this->sync->syncFromResponse($this->gatewayName(), $response, $this->gateways->currentTenantId());

        return $this->mapAccount($response);
    }

    /**
     * List connected accounts. LOCAL-FIRST: when the connected_accounts module is
     * ON the local mirror rows are returned (zero gateway calls) as a
     * Collection<PaymentConnectedAccount>; when OFF the gateway's list is projected
     * into a Collection<ConnectedAccount>.
     *
     * @return Collection<int, PaymentConnectedAccount>|Collection<int, ConnectedAccount>
     */
    public function listAccounts(ConnectAccountQuery $query): Collection
    {
        if ($this->schema->enabled('connected_accounts')) {
            $q = PaymentConnectedAccount::query()
                ->where('gateway', $this->gatewayName())
                ->where('tenant_id', $this->gateways->currentTenantId())
                ->orderBy('id')
                ->limit($query->limit);

            return $q->get();
        }

        $response = $this->connectDriver()->listAccounts($query);

        /** @var array<int, mixed> $data */
        $data = (array) $response->get('data', []);

        $accounts = [];

        foreach ($data as $object) {
            if (is_array($object)) {
                /** @var array<string, mixed> $object */
                $accounts[] = $this->mapAccountArray($object);
            }
        }

        return collect($accounts);
    }

    /**
     * Create a single-use, short-lived onboarding (or update) Account Link for the
     * given account. NEVER persisted — the returned url expires and is regenerated
     * on demand.
     */
    public function onboardingLink(
        string $accountRef,
        string $refreshUrl,
        string $returnUrl,
        AccountLinkType $type = AccountLinkType::AccountOnboarding,
    ): AccountLink {
        return $this->connectDriver()->createAccountLink(new AccountLinkRequest(
            accountReference: $accountRef,
            refreshUrl: $refreshUrl,
            returnUrl: $returnUrl,
            type: $type,
        ));
    }

    /**
     * Create a single-use Express-dashboard login link for the given account.
     * NEVER persisted.
     */
    public function loginLink(string $accountRef): AccountLink
    {
        return $this->connectDriver()->createLoginLink($accountRef);
    }

    /**
     * Force a fresh retrieve of the account and upsert the local mirror through the
     * sole-writer sync (so a drifted mirror is reconciled on demand). Returns the
     * projected DTO.
     */
    public function syncAccount(string $accountRef): ConnectedAccount
    {
        $response = $this->connectDriver()->retrieveAccount($accountRef);

        $this->sync->syncFromResponse($this->gatewayName(), $response, $this->gateways->currentTenantId());

        return $this->mapAccount($response);
    }

    /**
     * Resolve the driver and gate it on Contracts\SupportsConnectedAccounts +
     * Capability::ConnectedAccounts. There is no primitive to degrade to, so an
     * unsupported driver fails with a clear UnsupportedCapability (the
     * CustomerManager precedent).
     */
    private function connectDriver(): SupportsConnectedAccounts
    {
        $driver = $this->gateways->gateway();

        if (! $driver instanceof SupportsConnectedAccounts || ! $driver->supports(Capability::ConnectedAccounts)) {
            throw UnsupportedCapability::for($this->gatewayName(), Capability::ConnectedAccounts);
        }

        return $driver;
    }

    /**
     * The effective gateway name used for local persistence keys (the default
     * gateway — the Wave-3 surface takes no per-op selector).
     */
    private function gatewayName(): string
    {
        return $this->gateways->defaultGatewayName();
    }

    /**
     * Project a driver GatewayResponse (its raw() is the Stripe Account object)
     * into the final Data\ConnectedAccount DTO.
     */
    private function mapAccount(GatewayResponse $response): ConnectedAccount
    {
        $raw = $response->raw();
        $reference = $response->gatewayReference();

        if (($reference === null || $reference === '') && is_string($raw['id'] ?? null)) {
            $reference = $raw['id'];
        }

        return $this->buildAccount((string) ($reference ?? ''), $raw);
    }

    /**
     * Project a raw Stripe Account array (the gateway list path) into a
     * Data\ConnectedAccount DTO.
     *
     * @param  array<string, mixed>  $object
     */
    private function mapAccountArray(array $object): ConnectedAccount
    {
        $reference = is_string($object['id'] ?? null) ? $object['id'] : '';

        return $this->buildAccount($reference, $object);
    }

    /**
     * Shared raw -> DTO projection.
     *
     * @param  array<string, mixed>  $raw
     */
    private function buildAccount(string $reference, array $raw): ConnectedAccount
    {
        $typeValue = is_string($raw['type'] ?? null) ? $raw['type'] : null;
        $type = ($typeValue !== null ? AccountType::tryFrom($typeValue) : null) ?? AccountType::Standard;

        /** @var array<string, mixed> $requirements */
        $requirements = is_array($raw['requirements'] ?? null) ? $raw['requirements'] : [];

        $disabledReason = is_string($requirements['disabled_reason'] ?? null)
            ? $requirements['disabled_reason']
            : null;

        return new ConnectedAccount(
            reference: $reference,
            type: $type,
            chargesEnabled: (bool) ($raw['charges_enabled'] ?? false),
            payoutsEnabled: (bool) ($raw['payouts_enabled'] ?? false),
            detailsSubmitted: (bool) ($raw['details_submitted'] ?? false),
            requirements: $requirements,
            disabledReason: $disabledReason,
            raw: $raw,
        );
    }
}
