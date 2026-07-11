<?php

declare(strict_types=1);

namespace Gulf\Payments\Services;

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Events\ConnectedAccountCreated;
use Gulf\Payments\Events\ConnectedAccountDeauthorized;
use Gulf\Payments\Events\ConnectedAccountReady;
use Gulf\Payments\Events\ConnectedAccountRestricted;
use Gulf\Payments\Events\ConnectedAccountUpdated;
use Gulf\Payments\Models\PaymentConnectedAccount;
use Gulf\Payments\Support\Redactor;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * v2.0.0 Wave 3: the SOLE writer of payment_connected_accounts (module
 * 'connected_accounts').
 *
 * TWO convergent write sites route here so a given Stripe Connect account is
 * upserted IDENTICALLY no matter which observes it first:
 *  - the API path — ConnectManager create/retrieve/update/reject/sync, from the
 *    driver's Data\GatewayResponse envelope (via syncFromResponse);
 *  - the webhook path — account.updated / account.application.deauthorized,
 *    routed here PAYOUT-CLASS-STYLE by WebhookController's connect side branch
 *    (own claim-first dedupe slot; it NEVER reaches the transitioner and NEVER
 *    findByReference a payments row).
 *
 * Identity is (gateway, gateway_reference) — the gateway's own globally-unique
 * "acct_..." — with the wider (gateway, gateway_reference, tenant_id) matching
 * the RefundSync/CustomerSync atomic-upsert idiom (find / fill / save / catch
 * UniqueConstraintViolation / refetch-by-reference). Calling this from more than
 * one site for the same account is therefore idempotent.
 *
 * AFTER-COMMIT EVENTS:
 *  - ConnectedAccountCreated on a genuine INSERT; ConnectedAccountUpdated on a
 *    converging write to an existing row.
 *  - ConnectedAccountReady — FIRES EXACTLY ONCE, derived from the before->after
 *    flip of (charges_enabled && payouts_enabled) false->true INSIDE the upsert.
 *    There is NO marker column: the webhook-layer event-id dedupe plus this
 *    before/after compare make redelivery safe, so a steady-state account.updated
 *    where the account was already ready does NOT refire. PINNED — must never
 *    drift into fire-every-update. CONCURRENCY-SAFE: the before-snapshot is read
 *    under a row lock (lockForUpdate) inside the upsert transaction, so a
 *    concurrent DISTINCT-event writer (a second account.updated, or an API sync
 *    overlapping a webhook) serializes behind it and reads the already-flipped
 *    state; and the insert-race adopt path RECOMPUTES the snapshot from the
 *    winning row — so neither a concurrent update nor an insert race can fire
 *    Ready (or Restricted) twice for one genuine transition.
 *  - ConnectedAccountRestricted — on the before->after transition where
 *    requirements move to past_due OR requirements.disabled_reason becomes
 *    non-null.
 *  - ConnectedAccountDeauthorized — once, when a live row's deauthorized_at is
 *    first stamped.
 *
 * Every column write is Schema::hasColumn-guarded (R1 lesson) so a partial/
 * un-migrated table is never written a column it lacks. requirements/raw are
 * Redactor-scrubbed at rest. A no-op (module off) leaves the row hydrated but
 * unsaved so an API caller still receives a populated model.
 */
final class ConnectedAccountSync
{
    /**
     * Per-instance memo of hasColumn() probes for the connected-account columns.
     *
     * @var array<string, bool>
     */
    private array $columnExists = [];

    public function __construct(
        private readonly SchemaFeatures $schema,
        private readonly Dispatcher $events,
        private readonly Redactor $redactor,
    ) {}

    /**
     * The API path (envelope form): upsert a connected account from a driver
     * GatewayResponse whose raw() is the untouched Stripe Account object. Projects
     * the raw account into the persist fields (charges/payouts/details flags,
     * requirements, disabled_reason, metadata) and routes them through the SAME
     * shared locked persist() (atomic upsert + before/after event derivation) as
     * the webhook path, so the API and webhook paths converge on identical
     * rows/events.
     *
     * This is the entrypoint ConnectManager / BackfillConnectedAccountsCommand
     * call — the manager never re-projects the envelope into a Data\ConnectedAccount
     * just to persist it.
     */
    public function syncFromResponse(
        string $gateway,
        GatewayResponse $response,
        ?string $tenantId = null,
        ?Model $owner = null,
    ): PaymentConnectedAccount {
        $raw = $response->raw();

        $reference = $response->gatewayReference();
        if (($reference === null || $reference === '') && is_string($raw['id'] ?? null)) {
            $reference = $raw['id'];
        }

        $requirements = is_array($raw['requirements'] ?? null) ? $raw['requirements'] : [];
        $disabledReason = is_string($requirements['disabled_reason'] ?? null) ? $requirements['disabled_reason'] : null;

        return $this->persist(
            gateway: $gateway,
            reference: (string) ($reference ?? ''),
            type: is_string($raw['type'] ?? null) ? $raw['type'] : null,
            chargesEnabled: (bool) ($raw['charges_enabled'] ?? false),
            payoutsEnabled: (bool) ($raw['payouts_enabled'] ?? false),
            detailsSubmitted: (bool) ($raw['details_submitted'] ?? false),
            requirements: $requirements,
            disabledReason: $disabledReason,
            raw: $raw,
            metadata: $this->metadataFrom($raw),
            tenantId: $tenantId,
            owner: $owner,
        );
    }

    /**
     * The connect webhook entrypoint (payout-class-style): routes account.updated
     * to the upsert and account.application.deauthorized to the deauthorize path.
     * Returns false (no-op) when the module is off or the payload carries no
     * usable account reference. NEVER touches the transitioner.
     */
    public function syncFromWebhook(string $gateway, NormalizedEvent $event, ?string $tenantId = null): bool
    {
        if (! $this->schema->enabled('connected_accounts')) {
            return false;
        }

        $object = $event->raw['data']['object'] ?? null;

        if (! is_array($object)) {
            return false;
        }

        // account.application.deauthorized carries an APPLICATION object (ca_...),
        // so the account reference must come from the event's top-level 'account'
        // (NormalizedEvent::$connectedAccountId), never object.id.
        if (str_ends_with($event->type, 'application.deauthorized')) {
            $reference = $this->accountReference($event, null);

            if ($reference === null) {
                return false;
            }

            $this->syncDeauthorized($gateway, $reference);

            return true;
        }

        // account.updated: object IS the account; prefer the top-level 'account'
        // and fall back to object.id (they are the same acct_ for this event).
        $reference = $this->accountReference($event, is_string($object['id'] ?? null) ? $object['id'] : null);

        if ($reference === null) {
            return false;
        }

        $requirements = is_array($object['requirements'] ?? null) ? $object['requirements'] : [];
        $disabledReason = is_string($requirements['disabled_reason'] ?? null) ? $requirements['disabled_reason'] : null;
        $metadata = is_array($object['metadata'] ?? null) ? $object['metadata'] : null;

        $this->persist(
            gateway: $gateway,
            reference: $reference,
            type: is_string($object['type'] ?? null) ? $object['type'] : null,
            chargesEnabled: (bool) ($object['charges_enabled'] ?? false),
            payoutsEnabled: (bool) ($object['payouts_enabled'] ?? false),
            detailsSubmitted: (bool) ($object['details_submitted'] ?? false),
            requirements: $requirements,
            disabledReason: $disabledReason,
            raw: $object,
            metadata: $metadata,
            tenantId: $tenantId,
            owner: null,
        );

        return true;
    }

    // --- internals ----------------------------------------------------------

    /**
     * The shared atomic upsert + before/after event derivation for both the API
     * and webhook paths.
     *
     * @param  array<string, mixed>  $requirements
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>|null  $metadata
     */
    private function persist(
        string $gateway,
        string $reference,
        ?string $type,
        bool $chargesEnabled,
        bool $payoutsEnabled,
        bool $detailsSubmitted,
        array $requirements,
        ?string $disabledReason,
        array $raw,
        ?array $metadata,
        ?string $tenantId,
        ?Model $owner,
    ): PaymentConnectedAccount {
        /** @var class-string<PaymentConnectedAccount> $class */
        $class = PaymentConnectedAccount::class;

        $fill = function (PaymentConnectedAccount $row) use (
            $gateway, $reference, $type, $chargesEnabled, $payoutsEnabled,
            $detailsSubmitted, $requirements, $disabledReason, $raw, $metadata, $tenantId, $owner,
        ): void {
            $row->uuid = $row->uuid ?? (string) Str::orderedUuid();
            $row->gateway = $gateway;
            $row->gateway_reference = $reference;
            $row->tenant_id = $tenantId;

            // Bind the owner morph only when one is supplied AND the row is not
            // already owned — never clobber an existing binding (adopt-on-race).
            // The webhook path passes no owner, so it never disturbs a binding an
            // API create established.
            if ($owner !== null && $row->owner_id === null) {
                $this->setIfColumn($row, 'owner_type', $owner->getMorphClass());
                $this->setIfColumn($row, 'owner_id', $owner->getKey());
            }

            $this->setIfColumn($row, 'type', $type);
            $this->setIfColumn($row, 'charges_enabled', $chargesEnabled);
            $this->setIfColumn($row, 'payouts_enabled', $payoutsEnabled);
            $this->setIfColumn($row, 'details_submitted', $detailsSubmitted);
            $this->setIfColumn($row, 'disabled_reason', $disabledReason);
            $this->setIfColumn($row, 'requirements', $this->redactor->redact($requirements));
            $this->setIfColumn($row, 'raw', $this->redactor->redact($raw));

            if ($metadata !== null) {
                $this->setIfColumn($row, 'metadata', $metadata);
            }
        };

        // When the module is off, hydrate but do not persist — an API caller still
        // receives a populated model, and no event fires.
        if (! $this->schema->enabled('connected_accounts')) {
            $row = new $class;
            $fill($row);

            return $row;
        }

        // Serialize the before-snapshot with the write. The read + upsert + event
        // derivation run inside ONE transaction, and the pre-fill read takes a row
        // lock (lockForUpdate) so a concurrent DISTINCT-event writer BLOCKS until
        // this commits and then reads the already-flipped state — closing the
        // concurrent-update double-fire. The webhook path nests this inside
        // WebhookController's transaction (the lock still holds to the outer
        // commit); the API/ConnectManager path gets its OWN transaction here — so
        // BOTH paths funnel through the SAME locked persist(), covering the
        // API-sync-overlapping-a-webhook vector too. (lockForUpdate is a harmless
        // no-op on the SQLite test driver; the logic is correct for MySQL/Postgres.)
        /** @var PaymentConnectedAccount $row */
        $row = DB::transaction(function () use (
            $class, $gateway, $reference, $fill,
            $chargesEnabled, $payoutsEnabled, $requirements, $disabledReason,
        ): PaymentConnectedAccount {
            // The definitive existing row for this acct_ (found by the globally-
            // unique reference), read+LOCKED BEFORE fill so the before->after
            // compare is honest and a racing writer serializes behind it.
            $existing = $this->findByReference($gateway, $reference, lock: true);

            $wasReady = $this->isReady($existing);
            $wasRestricted = $this->isRestricted($existing);

            $isNew = $existing === null;
            $row = $existing ?? new $class;
            $fill($row);

            try {
                $row->save();
            } catch (UniqueConstraintViolationException) {
                // A concurrent upsert of the same (gateway, gateway_reference)
                // account won the insert race — refetch by the globally-unique
                // reference (never by the tenant-scoped key, which could miss the
                // winning row) and update. CRITICAL: recompute the before-snapshot
                // from the WINNER's ACTUAL prior state (it may ALREADY be ready/
                // restricted) BEFORE re-filling, so the adopting loser does NOT
                // refire Ready/Restricted for a flip the winner already owns — this
                // closes the insert-race stale-snapshot double-fire.
                $winner = $this->findByReference($gateway, $reference, lock: true);
                $wasReady = $this->isReady($winner);
                $wasRestricted = $this->isRestricted($winner);
                $row = $winner ?? new $class;
                $fill($row);
                $row->save();
                $isNew = false;
            }

            $this->dispatchAfterCommit($isNew ? new ConnectedAccountCreated($row) : new ConnectedAccountUpdated($row));

            // FIRE-ONCE: only on the false->true flip of (charges && payouts).
            $nowReady = $chargesEnabled && $payoutsEnabled;

            if (! $wasReady && $nowReady) {
                $this->dispatchAfterCommit(new ConnectedAccountReady($row));
            }

            // Restricted transition: requirements newly past_due OR disabled_reason
            // newly non-null.
            $nowRestricted = $this->requirementsPastDue($requirements) || ($disabledReason !== null && $disabledReason !== '');

            if (! $wasRestricted && $nowRestricted) {
                $this->dispatchAfterCommit(new ConnectedAccountRestricted($row));
            }

            return $row;
        });

        return $row;
    }

    /**
     * Stamp deauthorized_at on a live account row and fire
     * ConnectedAccountDeauthorized once. Idempotent: an absent row, or one already
     * carrying deauthorized_at, is a no-op so a redelivery never double-fires.
     * Never creates a row (an application object carries no account state).
     *
     * Public so the API path (ConnectManager::deleteAccount, which flips the local
     * mirror since a gateway delete does not always emit account.application.
     * deauthorized) and the backfill command can call it directly; the webhook
     * path reaches it via syncFromWebhook. $tenantId is accepted for call-site
     * symmetry but unused — the acct_ reference is globally unique per gateway, so
     * the lookup is never tenant-scoped. Module-gated so an off-module delete
     * no-ops instead of querying an absent table.
     */
    public function syncDeauthorized(string $gateway, string $reference, ?string $tenantId = null): void
    {
        if (! $this->schema->enabled('connected_accounts')) {
            return;
        }

        $row = $this->findByReference($gateway, $reference);

        if ($row === null) {
            return;
        }

        // A partial table lacking the column cannot record the stamp; treat the
        // account as not-yet-deauthorized so the intent still fires once.
        $guardable = $this->hasColumn('deauthorized_at');
        $already = $guardable && $row->deauthorized_at !== null;

        if ($already) {
            return;
        }

        if ($guardable) {
            $row->deauthorized_at = Carbon::now();
            $row->save();
        }

        $this->dispatchAfterCommit(new ConnectedAccountDeauthorized($row));
    }

    /**
     * Resolve the account reference from the event's top-level 'account'
     * (NormalizedEvent::$connectedAccountId), falling back to a supplied
     * object-derived id. Returns null when neither yields a usable acct_.
     */
    private function accountReference(NormalizedEvent $event, ?string $fallback): ?string
    {
        $account = $event->connectedAccountId;

        if (is_string($account) && $account !== '') {
            return $account;
        }

        return $fallback !== null && $fallback !== '' ? $fallback : null;
    }

    /**
     * Locate the row for a globally-unique (gateway, gateway_reference). When
     * $lock is true the SELECT takes a row lock (lockForUpdate) so a concurrent
     * distinct-event writer serializes behind it inside the enclosing transaction
     * (a no-op on SQLite; effective on MySQL/Postgres). persist() passes lock:true
     * for its before-snapshot + adopt refetch; syncDeauthorized's own idempotency
     * marker (deauthorized_at) does not need it.
     */
    private function findByReference(string $gateway, string $reference, bool $lock = false): ?PaymentConnectedAccount
    {
        /** @var class-string<PaymentConnectedAccount> $class */
        $class = PaymentConnectedAccount::class;

        $query = $class::query()
            ->where('gateway', $gateway)
            ->where('gateway_reference', $reference);

        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    private function isReady(?PaymentConnectedAccount $row): bool
    {
        return $row !== null && (bool) $row->charges_enabled && (bool) $row->payouts_enabled;
    }

    private function isRestricted(?PaymentConnectedAccount $row): bool
    {
        if ($row === null) {
            return false;
        }

        $requirements = is_array($row->requirements) ? $row->requirements : [];
        $disabled = is_string($row->disabled_reason) && $row->disabled_reason !== '';

        return $this->requirementsPastDue($requirements) || $disabled;
    }

    /**
     * @param  array<string, mixed>  $requirements
     */
    private function requirementsPastDue(array $requirements): bool
    {
        $pastDue = $requirements['past_due'] ?? null;

        return is_array($pastDue) && $pastDue !== [];
    }

    /**
     * The account's metadata bag from a raw payload, or null when absent.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>|null
     */
    private function metadataFrom(array $raw): ?array
    {
        return is_array($raw['metadata'] ?? null) ? $raw['metadata'] : null;
    }

    /**
     * Set a column only when it exists (hasColumn-guarded), so a partial/
     * un-migrated table is never written a column it lacks (R1 lesson).
     */
    private function setIfColumn(PaymentConnectedAccount $row, string $column, mixed $value): void
    {
        if ($this->hasColumn($column)) {
            $row->setAttribute($column, $value);
        }
    }

    /**
     * Probe (and memoize) whether a payment_connected_accounts column exists on
     * the payments connection.
     */
    private function hasColumn(string $column): bool
    {
        if (array_key_exists($column, $this->columnExists)) {
            return $this->columnExists[$column];
        }

        $table = $this->schema->tableFor('connected_accounts') ?? 'payment_connected_accounts';

        return $this->columnExists[$column] = (new PaymentConnectedAccount)
            ->getConnection()
            ->getSchemaBuilder()
            ->hasColumn($table, $column);
    }

    private function dispatchAfterCommit(object $event): void
    {
        DB::afterCommit(function () use ($event): void {
            $this->events->dispatch($event);
        });
    }
}
