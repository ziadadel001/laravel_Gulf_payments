<?php

declare(strict_types=1);

namespace Gulf\Payments;

use Gulf\Payments\Contracts\SupportsConnectedAccounts;
use Gulf\Payments\Contracts\SupportsPayouts;
use Gulf\Payments\Contracts\SupportsTransfers;
use Gulf\Payments\Data\AccountLink;
use Gulf\Payments\Data\AccountLinkRequest;
use Gulf\Payments\Data\ApplicationFeeRefund;
use Gulf\Payments\Data\ConnectAccountQuery;
use Gulf\Payments\Data\ConnectAccountRequest;
use Gulf\Payments\Data\ConnectAccountUpdate;
use Gulf\Payments\Data\ConnectedAccount;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\Payout;
use Gulf\Payments\Data\PayoutQuery;
use Gulf\Payments\Data\Transfer;
use Gulf\Payments\Data\TransferQuery;
use Gulf\Payments\Data\TransferRequest;
use Gulf\Payments\Enums\AccountLinkType;
use Gulf\Payments\Enums\AccountType;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Models\PaymentConnectedAccount;
use Gulf\Payments\Models\PaymentTransfer;
use Gulf\Payments\Services\ConnectedAccountSync;
use Gulf\Payments\Services\PayoutSync;
use Gulf\Payments\Services\TransferSync;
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
        private readonly TransferSync $transfers,
        private readonly PayoutSync $payouts,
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

    // --- v2.0.0 Wave 5: money movement (transfers + payouts + fee refunds) ----
    //
    // WRITES route through the SOLE writers Services\TransferSync (payment_transfers)
    // and Services\PayoutSync (payment_payouts / payment_fees) so the API path and
    // the transfer.*/payout.* connect-webhook path converge on identical rows +
    // after-commit events. Every op returns a final Data DTO / Collection — the
    // lossless GatewayResponse envelope never leaks. Each op is gated on the
    // matching side-interface + Capability (the connectDriver() precedent).

    /**
     * Create a transfer (platform balance -> connected account). Persists the
     * payment_transfers row through TransferSync (which fires TransferCreated
     * after-commit) and returns the projected Data\Transfer.
     */
    public function transfer(TransferRequest $request): Transfer
    {
        // R-PAYOUT-GUARD: an empty destination would create a transfer to nowhere
        // (or, on some drivers, mis-route funds). Reject at the manager boundary.
        $this->requireAccountRef($request->destinationAccount, 'transfer', 'TransferRequest::destinationAccount');

        $response = $this->transferDriver()->createTransfer($request);

        $this->transfers->syncFromResponse($this->gatewayName(), $response, $this->gateways->currentTenantId());

        return $this->mapTransfer($response);
    }

    /**
     * Reverse a transfer (fully or partially) by its tr_ reference. Persists the
     * updated amount_reversed through TransferSync (which fires TransferReversed
     * with the DELTA after-commit) and returns the projected Data\Transfer.
     */
    public function reverseTransfer(string $transferRef, ?Money $amount = null): Transfer
    {
        $response = $this->transferDriver()->reverseTransfer($transferRef, $amount);

        $this->transfers->syncFromResponse($this->gatewayName(), $response, $this->gateways->currentTenantId());

        return $this->mapTransfer($response);
    }

    /**
     * Retrieve a single transfer by its tr_ reference (a pure gateway read — does
     * NOT re-sync the local mirror, mirroring retrieveAccount()).
     */
    public function retrieveTransfer(string $transferRef): Transfer
    {
        return $this->mapTransfer($this->transferDriver()->retrieveTransfer($transferRef));
    }

    /**
     * List transfers. LOCAL-FIRST: when the transfers module is ON the local
     * mirror rows are returned (zero gateway calls) as a Collection<PaymentTransfer>,
     * filtered by the query's destination / transfer group; when OFF the gateway's
     * list is projected into a Collection<Transfer>.
     *
     * @return Collection<int, PaymentTransfer>|Collection<int, Transfer>
     */
    public function listTransfers(TransferQuery $query): Collection
    {
        if ($this->schema->enabled('transfers')) {
            $q = PaymentTransfer::query()
                ->where('gateway', $this->gatewayName())
                ->where('tenant_id', $this->gateways->currentTenantId());

            if ($query->destinationAccount !== null) {
                $q->where('connected_account_id', $query->destinationAccount);
            }

            if ($query->transferGroup !== null) {
                $q->where('transfer_group', $query->transferGroup);
            }

            return $q->orderBy('id')->limit($query->limit)->get();
        }

        $response = $this->transferDriver()->listTransfers($query);

        /** @var array<int, mixed> $data */
        $data = (array) $response->get('data', []);

        $transfers = [];

        foreach ($data as $object) {
            if (is_array($object)) {
                /** @var array<string, mixed> $object */
                $transfers[] = $this->buildTransfer($this->stringId($object), $object);
            }
        }

        return collect($transfers);
    }

    /**
     * Create a payout of the connected account's balance to its bank. Persists the
     * acct-scoped payment_payouts row through PayoutSync (which fires PayoutReceived
     * after-commit on a genuine insert) and returns the projected Data\Payout.
     */
    public function createPayout(string $acctRef, Money $amount): Payout
    {
        // R-PAYOUT-GUARD (money-safety BLOCKER): an empty acct ref would fall through
        // StripeGateway::requestOptions (which only emits the Stripe-Account header
        // when acct !== '') and silently create a PLATFORM payout — real money to the
        // wrong bank account. Reject at the manager boundary (covers EVERY driver).
        $this->requireAccountRef($acctRef, 'createPayout');

        $response = $this->payoutDriver()->createPayout($acctRef, $amount);

        $this->payouts->syncFromResponse($this->gatewayName(), $response, $acctRef, $this->gateways->currentTenantId());

        return $this->mapPayout($response, $acctRef);
    }

    /**
     * List a connected account's payouts (acct-scoped gateway read, projected).
     *
     * @return Collection<int, Payout>
     */
    public function listPayouts(string $acctRef, PayoutQuery $query): Collection
    {
        // R-PAYOUT-GUARD: an empty acct ref would list the PLATFORM's payouts (no
        // Stripe-Account header), leaking cross-account data. Reject at the boundary.
        $this->requireAccountRef($acctRef, 'listPayouts');

        $response = $this->payoutDriver()->listPayouts($acctRef, $query);

        /** @var array<int, mixed> $data */
        $data = (array) $response->get('data', []);

        $payouts = [];

        foreach ($data as $object) {
            if (is_array($object)) {
                /** @var array<string, mixed> $object */
                $payouts[] = $this->buildPayout($this->stringId($object), $object, $acctRef);
            }
        }

        return collect($payouts);
    }

    /**
     * Retrieve a single payout by its po_ reference, scoped to the connected
     * account (a pure acct-scoped gateway read).
     */
    public function retrievePayout(string $acctRef, string $payoutRef): Payout
    {
        // R-PAYOUT-GUARD: an empty acct ref would retrieve against the PLATFORM (no
        // Stripe-Account header), reading the wrong account. Reject at the boundary.
        $this->requireAccountRef($acctRef, 'retrievePayout');

        return $this->mapPayout($this->payoutDriver()->retrievePayout($acctRef, $payoutRef), $acctRef);
    }

    /**
     * Refund an application fee (fr_) by its fee_ reference (PLATFORM-scoped). Edge 2
     * OWNS the payment_fees.refunded_amount write + the ApplicationFeeRefunded event,
     * both routed through PayoutSync (the sole writer of payment_fees). Returns the
     * projected Data\ApplicationFeeRefund.
     */
    public function refundApplicationFee(string $feeRef, ?Money $amount = null): ApplicationFeeRefund
    {
        $response = $this->payoutDriver()->refundApplicationFee($feeRef, $amount);

        $refund = $this->mapApplicationFeeRefund($response, $feeRef);

        $this->payouts->recordApplicationFeeRefund(
            $this->gatewayName(),
            $refund->applicationFee,
            $refund->reference,
            $refund->amount,
            $this->gateways->currentTenantId(),
        );

        return $refund;
    }

    /**
     * R-PAYOUT-GUARD: reject an empty (or whitespace-only) connected-account
     * reference at the manager boundary BEFORE any driver call. An empty acct ref
     * silently degrades a connected-account money-movement op into a PLATFORM op
     * (StripeGateway::requestOptions only emits the Stripe-Account header when the
     * acct is non-empty), so createPayout('', ...) would move real money on the
     * platform balance. Covers every driver, since it runs before driver dispatch.
     */
    private function requireAccountRef(string $accountRef, string $op, string $label = 'connected-account reference'): void
    {
        if (trim($accountRef) === '') {
            throw new InvalidArgumentException(
                "Payments::connect()->{$op}() requires a non-empty {$label}; an empty account ".
                'reference would silently target the PLATFORM balance instead of the connected account.'
            );
        }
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

    /**
     * Resolve the driver and gate it on Contracts\SupportsTransfers +
     * Capability::Transfers (the connectDriver() precedent).
     */
    private function transferDriver(): SupportsTransfers
    {
        $driver = $this->gateways->gateway();

        if (! $driver instanceof SupportsTransfers || ! $driver->supports(Capability::Transfers)) {
            throw UnsupportedCapability::for($this->gatewayName(), Capability::Transfers);
        }

        return $driver;
    }

    /**
     * Resolve the driver and gate it on Contracts\SupportsPayouts +
     * Capability::Payouts (the connectDriver() precedent).
     */
    private function payoutDriver(): SupportsPayouts
    {
        $driver = $this->gateways->gateway();

        if (! $driver instanceof SupportsPayouts || ! $driver->supports(Capability::Payouts)) {
            throw UnsupportedCapability::for($this->gatewayName(), Capability::Payouts);
        }

        return $driver;
    }

    /**
     * Project a driver GatewayResponse (its raw() is a Stripe Transfer object)
     * into the final Data\Transfer DTO.
     */
    private function mapTransfer(GatewayResponse $response): Transfer
    {
        $raw = $response->raw();
        $reference = $response->gatewayReference();

        if (($reference === null || $reference === '') && is_string($raw['id'] ?? null)) {
            $reference = $raw['id'];
        }

        return $this->buildTransfer((string) ($reference ?? ''), $raw);
    }

    /**
     * Shared raw -> Data\Transfer projection.
     *
     * @param  array<string, mixed>  $raw
     */
    private function buildTransfer(string $reference, array $raw): Transfer
    {
        $currency = is_string($raw['currency'] ?? null) ? strtoupper($raw['currency']) : 'USD';
        $amount = is_numeric($raw['amount'] ?? null) ? (int) $raw['amount'] : 0;
        $amountReversed = is_numeric($raw['amount_reversed'] ?? null) ? (int) $raw['amount_reversed'] : 0;

        return new Transfer(
            reference: $reference,
            amount: Money::ofMinor($amount, $currency),
            amountReversed: Money::ofMinor($amountReversed, $currency),
            destinationAccount: (string) ($this->stringOrNull($raw['destination'] ?? null) ?? ''),
            transferGroup: $this->stringOrNull($raw['transfer_group'] ?? null),
            sourceTransaction: $this->stringOrNull($raw['source_transaction'] ?? null),
            status: $this->stringOrNull($raw['status'] ?? null),
            raw: $raw,
        );
    }

    /**
     * Project a driver GatewayResponse (its raw() is a Stripe Payout object) into
     * the final Data\Payout DTO. $connectedAccountId is the acct the op was scoped
     * to (set for a connected payout).
     */
    private function mapPayout(GatewayResponse $response, ?string $connectedAccountId): Payout
    {
        $raw = $response->raw();
        $reference = $response->gatewayReference();

        if (($reference === null || $reference === '') && is_string($raw['id'] ?? null)) {
            $reference = $raw['id'];
        }

        return $this->buildPayout((string) ($reference ?? ''), $raw, $connectedAccountId);
    }

    /**
     * Shared raw -> Data\Payout projection.
     *
     * @param  array<string, mixed>  $raw
     */
    private function buildPayout(string $reference, array $raw, ?string $connectedAccountId): Payout
    {
        $currency = is_string($raw['currency'] ?? null) ? strtoupper($raw['currency']) : 'USD';
        $amount = is_numeric($raw['amount'] ?? null) ? (int) $raw['amount'] : 0;

        return new Payout(
            reference: $reference,
            amount: Money::ofMinor($amount, $currency),
            status: $this->stringOrNull($raw['status'] ?? null),
            connectedAccountId: $connectedAccountId,
            raw: $raw,
        );
    }

    /**
     * Project a driver GatewayResponse (its raw() is a Stripe ApplicationFeeRefund
     * fr_ object) into the final Data\ApplicationFeeRefund DTO. The parent
     * application fee id (`fee`) falls back to the requested $feeRef.
     */
    private function mapApplicationFeeRefund(GatewayResponse $response, string $feeRef): ApplicationFeeRefund
    {
        $raw = $response->raw();
        $reference = $response->gatewayReference();

        if (($reference === null || $reference === '') && is_string($raw['id'] ?? null)) {
            $reference = $raw['id'];
        }

        $currency = is_string($raw['currency'] ?? null) ? strtoupper($raw['currency']) : 'USD';
        $amount = is_numeric($raw['amount'] ?? null) ? (int) $raw['amount'] : 0;

        return new ApplicationFeeRefund(
            reference: (string) ($reference ?? ''),
            applicationFee: $this->stringOrNull($raw['fee'] ?? null) ?? $feeRef,
            amount: Money::ofMinor($amount, $currency),
            raw: $raw,
        );
    }

    /**
     * The string 'id' of a raw list element, or '' when absent.
     *
     * @param  array<string, mixed>  $object
     */
    private function stringId(array $object): string
    {
        return is_string($object['id'] ?? null) ? $object['id'] : '';
    }

    /**
     * Normalize an expandable Stripe field (a string id or an object exposing an
     * "id") to its string reference; null when neither.
     */
    private function stringOrNull(mixed $value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        if (is_array($value) && is_string($value['id'] ?? null) && $value['id'] !== '') {
            return $value['id'];
        }

        return null;
    }
}
