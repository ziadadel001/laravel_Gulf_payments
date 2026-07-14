<?php

declare(strict_types=1);

namespace Gulf\Payments;

use Carbon\CarbonImmutable;
use Closure;
use Gulf\Payments\Concerns\HasGatewayCustomer;
use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\PaymentFlow;
use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Contracts\PaymentRepository;
use Gulf\Payments\Contracts\SupportsConnectedAccountScoping;
use Gulf\Payments\Data\ConnectContext;
use Gulf\Payments\Data\Customer;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\FlowResult;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\PaymentMethodResult;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\ChargeModel;
use Gulf\Payments\Enums\FlowResultType;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\PaymentBalanceCharged;
use Gulf\Payments\Events\PaymentBalanceSettlementExhausted;
use Gulf\Payments\Events\PaymentCanceled;
use Gulf\Payments\Events\PaymentCaptured;
use Gulf\Payments\Events\PaymentEvent;
use Gulf\Payments\Events\PaymentExpired;
use Gulf\Payments\Events\PaymentFailed;
use Gulf\Payments\Events\PaymentSucceeded;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\Flows\SaveCardFlow;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentLineItem;
use Gulf\Payments\Models\PaymentSubscription;
use Gulf\Payments\Services\ConnectedAccountSync;
use Gulf\Payments\Services\CustomerSync;
use Gulf\Payments\Services\PayoutSync;
use Gulf\Payments\Services\RefundSync;
use Gulf\Payments\Services\TransferSync;
use Gulf\Payments\Services\VaultSync;
use Gulf\Payments\State\PaymentTransitioner;
use Gulf\Payments\Support\SchemaFeatures;
use Gulf\Payments\Support\SettlementPolicy;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;

/**
 * The public entrypoint behind the Payments facade.
 *
 *   Payments::flow('pay_now')->charge(Money::of('12.50','USD'))->execute();
 *
 * flow() returns a fresh PendingPaymentBuilder seeded with the named flow's
 * config; execute() calls back into executeBuilder() here, which assembles the
 * FlowContext, mints the effective idempotency key, persists the 'created' row
 * BEFORE the gateway call (SPEC §5.4), runs the resolved strategy's initiate(),
 * and hands the result to the PaymentTransitioner.
 */
class PaymentManager
{
    /**
     * WAVE 2: the optional-schema-module gate for the write sites below
     * (refund rows, line items, vault/customer upsert). OPTIONAL, TRAILING,
     * and default-null so the existing provider binding (which constructs this
     * class with exactly 6 args) keeps compiling unchanged; when null it is
     * resolved lazily via the container on first use — see schemaFeatures().
     * INTEGRATOR: wire the 7th constructor arg explicitly to skip that lazy
     * resolve (see integratorNotes for the exact new arg order).
     */
    private ?SchemaFeatures $schema;

    public function __construct(
        private readonly Container $container,
        private readonly ConfigRepository $config,
        private readonly GatewayManager $gateways,
        private readonly PaymentRepository $repository,
        private readonly PaymentTransitioner $transitioner,
        private readonly Dispatcher $events,
        ?SchemaFeatures $schema = null,
    ) {
        $this->schema = $schema;
    }

    /**
     * Begin a fluent payment for the named flow (default =
     * config('payments.default')). Returns a fresh builder seeded with the
     * flow's {gateway, strategy, params}.
     */
    public function flow(?string $name = null): PendingPaymentBuilder
    {
        $name ??= (string) $this->config->get('payments.default');

        $flowConfig = $this->config->get("payments.flows.{$name}");

        if (! is_array($flowConfig)) {
            throw GatewayConfigurationException::undefinedFlow($name);
        }

        return new PendingPaymentBuilder($this, $name, $flowConfig);
    }

    /**
     * Shortcut: begin a charge on the default flow. Equivalent to
     * flow()->charge($amount).
     */
    public function charge(Money $amount): PendingPaymentBuilder
    {
        return $this->flow()->charge($amount);
    }

    /**
     * Shortcut: begin a payment on the default flow attached to a subject.
     * Equivalent to flow()->for($subject).
     */
    public function forSubject(Model $subject): PendingPaymentBuilder
    {
        return $this->flow()->for($subject);
    }

    /**
     * Shortcut: locate a persisted payment record by its public UUID (null when
     * none matches). A thin read over the repository seam.
     */
    public function find(string $uuid): ?PaymentRecord
    {
        return $this->repository->findByUuid($uuid);
    }

    /**
     * Resolve a driver by gateway name (delegates to the GatewayManager).
     */
    public function gateway(?string $name = null): GatewayDriver
    {
        return $this->gateways->gateway($name);
    }

    /**
     * Register a custom driver factory (delegates to the GatewayManager).
     *
     * @param  Closure(Container, array<string, mixed>): GatewayDriver  $factory
     */
    public function extend(string $name, Closure $factory): self
    {
        $this->gateways->extend($name, $factory);

        return $this;
    }

    /**
     * Register a flow strategy name => class mapping (delegates to the
     * GatewayManager registry). M2 flows self-register via the provider.
     *
     * @param  class-string  $class
     */
    public function registerFlow(string $name, string $class): self
    {
        $this->gateways->registerFlow($name, $class);

        return $this;
    }

    /**
     * Swap the container binding for a Testing\FakePaymentManager and return it.
     *
     * The fake ships in M2; to avoid a hard compile-time dependency on an
     * unwritten class it is resolved lazily by class-string. A clear error is
     * raised if it is invoked before M2 provides the class.
     */
    public function fake(): object
    {
        $fakeClass = 'Gulf\\Payments\\Testing\\FakePaymentManager';

        if (! class_exists($fakeClass)) {
            throw new \RuntimeException(
                'Payments::fake() ships in Milestone 2 (Gulf\\Payments\\Testing\\FakePaymentManager is not available yet).'
            );
        }

        /** @var object $fake */
        $fake = $this->container->make($fakeClass);

        $this->container->instance(self::class, $fake);

        // Clear the facade's cached instance so Payments::/Payment:: (both keyed on
        // PaymentManager::class) re-resolve the fake rather than the manager already
        // cached from the Payments::fake() call itself.
        Facade::clearResolvedInstance(self::class);

        return $fake;
    }

    /**
     * WAVE v2.0.0: the refund sub-manager (cross-edge coherent with the planned
     * Payments::customers()/Payments::connect()). Returns a fresh RefundManager
     * wired with the collaborators this manager already holds; the legacy
     * Payments::refund() primitive stays byte-identical for simple one-shots.
     *
     *   Payments::refunds()->of($uuid)->amount($m)->execute();
     *   Payments::refunds()->list($uuid);          // Collection<Data\RefundDetail>
     *   Payments::refunds()->retrieve($re);
     *   Payments::refunds()->cancel($re);          // requires_action only
     */
    public function refunds(): RefundManager
    {
        return new RefundManager(
            $this,
            $this->repository,
            $this->gateways,
            $this->transitioner,
            $this->events,
            $this->schemaFeatures(),
        );
    }

    /**
     * WAVE v2.0.0 (Wave 2): the customer sub-manager behind Payments::customers()
     * (cross-edge coherent with Payments::refunds()/connect()). Thin orchestration
     * over the OPTIONAL Contracts\ManagesCustomers side-interface plus the
     * Services\CustomerSync / Services\VaultSync sole-writers.
     *
     *   Payments::customers()->create($profile, $user);
     *   Payments::customers()->createOrGet($user);
     *   Payments::customers()->attach($cus, $pm);
     *   Payments::customers()->saveCard($user, ['return_url' => ...]);
     */
    public function customers(): CustomerManager
    {
        return new CustomerManager(
            $this,
            $this->gateways,
            $this->container->make(CustomerSync::class),
            $this->container->make(VaultSync::class),
            $this->schemaFeatures(),
        );
    }

    /**
     * WAVE v2.0.0 (Wave 3): the connected-account sub-manager behind
     * Payments::connect() (cross-edge coherent with Payments::refunds()/customers()).
     * Thin orchestration over the OPTIONAL Contracts\SupportsConnectedAccounts
     * side-interface plus the Services\ConnectedAccountSync sole-writer.
     *
     *   Payments::connect()->createAccount($request);
     *   Payments::connect()->onboardingLink($ref, $refresh, $return);
     *   Payments::connect()->listAccounts($query);   // Collection (local-first)
     *   Payments::connect()->syncAccount($ref);
     */
    public function connect(): ConnectManager
    {
        return new ConnectManager(
            $this->gateways,
            $this->container->make(ConnectedAccountSync::class),
            $this->schemaFeatures(),
            $this->container->make(TransferSync::class),
            $this->container->make(PayoutSync::class),
        );
    }

    /**
     * Internal: assemble the FlowContext from a builder, persist the 'created'
     * row, run the strategy's initiate(), and transition. Registers the
     * builder's on* sugar as scoped listeners BEFORE initiate() so a synchronous
     * terminal event still reaches them.
     */
    public function executeBuilder(PendingPaymentBuilder $builder): PendingPayment
    {
        $flowConfig = $builder->flowConfig();
        $gatewayName = $builder->gatewayOverride() ?? ($flowConfig['gateway'] ?? null);

        if (! is_string($gatewayName) || $gatewayName === '') {
            throw GatewayConfigurationException::missingDriver($builder->flowName());
        }

        $strategyName = $flowConfig['strategy'] ?? null;

        if (! is_string($strategyName) || $strategyName === '') {
            throw GatewayConfigurationException::undefinedFlow($builder->flowName());
        }

        $strategy = $this->resolveStrategy($strategyName);
        $driver = $this->gateways->gateway($gatewayName);

        $amount = $this->resolveAmount($builder);
        $tenantId = $this->gateways->currentTenantId();

        // WAVE 4 (Connect charge models): the per-charge ConnectContext threaded
        // via FlowContext.$connect. A DIRECT charge's pi_ lives ON the connected
        // account, so its acct dimensions the idempotency key (two sellers' same
        // underlying key never share a global key) AND is persisted on the row for
        // follow-up header replay. DESTINATION/SEPARATE leave the row acct-null (the
        // pi_ is on the platform). No connect → null → byte-identical.
        $connect = $builder->connectContext();

        // WAVE 4.1 (Ruling B): the runtime capability guard at CHARGE EXECUTION
        // (NOT the builder verbs). A connect-tagged charge must fail loudly on a
        // driver that disclaims the matching capability — this ONE chokepoint
        // closes all four bypasses (a runtime verb with no config `connect` block;
        // a scalar connect marker; console/queue boot where ConfigValidator never
        // ran; a driver unresolvable at boot). ChargeModel::SeparateTransfer needs
        // NO new capability in Wave 4 (tag-only — Wave 5's Transfers capability
        // gates the transfer op itself), so it is intentionally not guarded here.
        if ($connect !== null) {
            $requiredCapability = match ($connect->model) {
                ChargeModel::Direct => Capability::DirectCharge,
                ChargeModel::Destination => Capability::DestinationCharge,
                ChargeModel::SeparateTransfer => null,
            };

            if ($requiredCapability !== null && ! $driver->supports($requiredCapability)) {
                throw UnsupportedCapability::for($gatewayName, $requiredCapability);
            }
        }

        $directAccountId = $connect !== null && $connect->model === ChargeModel::Direct
            ? $connect->accountId
            : null;

        $effectiveKey = $this->gateways->effectiveIdempotencyKey(
            $builder->idempotencyKeyInput(),
            $tenantId,
            $directAccountId,
        );

        // Fable finding 5 (ratified v2.1 deliverable): opt-in auto-resolution of the
        // ->for() owner's existing cus_ into the charge. Off by default => the
        // effective reference is exactly the builder's explicit ->customer() (null
        // when none), so the default path is byte-identical.
        $customerReference = $this->resolveEffectiveCustomer($builder);

        $context = $this->buildContext($builder, $flowConfig, $amount, $effectiveKey, $tenantId, $customerReference, $connect);

        // Persist the 'created' ledger row BEFORE the gateway call (SPEC §5.4)
        // so a webhook that races ahead can match it.
        $record = $this->repository->create($this->newRowAttributes(
            $builder,
            $flowConfig,
            $gatewayName,
            $strategyName,
            $amount,
            $effectiveKey,
            $tenantId,
            $customerReference,
            $directAccountId,
        ));

        // WAVE 2 item B: immutable charge-time line-item snapshot, guarded by
        // SchemaFeatures. Written immediately after the row persists (never
        // before — the FK needs the payment's real id); a no-op when the
        // builder stashed nothing or the 'line_items' module is off.
        $this->recordLineItems($record, $builder->lineItems());

        // WAVE 2 (Fable change 3): a save_card row is meant to attach to a
        // customer/owner, never to a billable subject (an Order). SaveCardFlow logs
        // a soft warning (no hard block) when the just-persisted save_card row DOES
        // carry a subject that already has monetary siblings. Called here (not in
        // initiate) because the subject is known only at this seam.
        if ($strategy instanceof SaveCardFlow) {
            $strategy->warnIfBillableSubject($record);
        }

        // Wire the on* sugar as process-local, payment-scoped one-off listeners
        // BEFORE initiate() so a synchronous terminal outcome still fires them.
        // Scoped by the record UUID, which is always present (unlike the
        // idempotency key, which is null when idempotency is disabled).
        $this->registerScopedCallbacks($builder, $record->uuid());

        $result = $strategy->initiate($context, $driver);

        $this->transitioner->applyResult($record, $result, isInitiation: true);

        // A deposit_balance deposit saves the payment method for the later
        // off-session balance charge — record the saved PM ref (and re-stamp
        // balance_due, already set on the created row) so settleBalance() can
        // charge it. Reading from the result's raw GatewayResponse keeps this
        // out of the FlowResult contract; a non-deposit flow simply has no
        // 'payment_method' key and is unaffected.
        $this->recordSavedPaymentMethod($record, $result);

        // WAVE 3: the recurring flow's opt-in subscription schedule. When the
        // builder called ->recurEvery($period) AND the 'subscriptions' module is
        // installed, anchor a payment_subscriptions row to this first charge so
        // SettleDueSubscriptions (or an explicit chargeSubscription) renews it. A
        // no-op otherwise.
        $this->recordSubscription($record, $builder, $amount);

        return new PendingPayment($result, $record);
    }

    /**
     * WAVE 3: off-session-charge the next period of a recurring subscription.
     *
     * Loads the payment_subscriptions row, charges the saved off-session PM for
     * the subscription amount, and persists the renewal as a NORMAL payments row
     * parented to the anchor (so refund/void/dispute work on it unchanged). The
     * idempotency key is deterministic — 'sub:<uuid>:p<period>:r<retry>' — so a
     * concurrent duplicate of the SAME period+attempt collides on the unique index
     * and no-ops (never double-charges), while a genuine dunning retry (a distinct
     * retry_attempt) re-attempts the card.
     *
     * On success: advance period_index, reset retry_attempt, push next_charge_at by
     * one period, status active. On a hard off-session decline
     * (PaymentDeclinedException): mark the renewal row Failed and advance the
     * dunning ladder — status past_due + retry_attempt++, until the settlement
     * ceiling (config('payments.settlement.*')) is hit, at which point the
     * subscription is canceled and PaymentBalanceSettlementExhausted fires. The
     * exception is rethrown so the caller/sweep observes the decline.
     *
     * $cause threads the audit actor: SettleDueSubscriptions passes 'job', an
     * explicit call defaults to 'manual'.
     */
    public function chargeSubscription(string $subscriptionUuid, string $cause = 'manual'): PendingPayment
    {
        $subscription = $this->loadSubscription($subscriptionUuid);

        if ($subscription->status === PaymentSubscription::STATUS_CANCELED) {
            throw new GatewayConfigurationException(
                "Subscription [{$subscriptionUuid}] is canceled and cannot be charged.",
                ['subscription' => $subscriptionUuid],
            );
        }

        $anchor = $this->loadRecordById($subscription->anchor_payment_id);
        $driver = $this->gateways->gateway($anchor->gateway());

        $savedPm = $subscription->saved_payment_method;

        if ($savedPm === null || $savedPm === '') {
            throw new GatewayConfigurationException(
                "Cannot charge subscription [{$subscriptionUuid}]: no saved payment method; the anchor charge ".
                'must reach succeeded and save a PM first.',
                ['subscription' => $subscriptionUuid],
            );
        }

        $amount = Money::ofMinor((int) $subscription->amount_minor, (string) $subscription->currency);
        $customerRef = $subscription->customer_reference;

        $periodIndex = (int) $subscription->period_index;
        $retryAttempt = (int) $subscription->retry_attempt;

        // Deterministic-yet-retry-distinct key (mirrors the Wave-1 idempotency
        // lesson): p<period> pins the billing period, r<retry> distinguishes a
        // genuine dunning retry from a concurrent duplicate.
        $deterministic = 'sub:'.$subscription->uuid.':p'.$periodIndex.':r'.$retryAttempt;
        $effectiveKey = $this->gateways->effectiveIdempotencyKey($deterministic, $anchor->tenantId());

        // Persist the renewal row BEFORE the gateway call; a concurrent duplicate
        // of this exact period+attempt collides on the single-column unique index.
        try {
            $child = $this->repository->create([
                'idempotency_key' => $effectiveKey,
                'flow' => $anchor->flow(),
                'gateway' => $anchor->gateway(),
                'strategy' => $anchor->strategy(),
                'status' => PaymentStatus::Created,
                'currency' => $amount->currency(),
                'amount_authorized' => 0,
                'amount_captured' => 0,
                'amount_refunded' => 0,
                'tenant_id' => $anchor->tenantId(),
                'parent_id' => $anchor->id(),
                'customer_reference' => $customerRef,
                'saved_payment_method' => $savedPm,
                'metadata' => $anchor->metadata(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // FOLLOW-UP #2: the deterministic key already has a row. Distinguish a
            // GENUINE concurrent charger (or an already-settled attempt) from a
            // STALE Created child stranded by a prior transient failure or a crash
            // between this insert and the gateway call — the latter would otherwise
            // wedge the subscription forever (every retry re-collides and no-ops,
            // since retry_attempt only advances on a decline). Load the row: adopt
            // it and proceed ONLY when it is still Created with no gateway
            // reference (nothing charged yet); the same key forwarded to the
            // gateway dedupes a true concurrent double-send. Otherwise keep the
            // no-op.
            $existing = $effectiveKey !== null
                ? $this->repository->findByIdempotencyKey($effectiveKey, $anchor->tenantId())
                : null;

            if ($existing !== null
                && $existing->status() === PaymentStatus::Created
                && ($existing->gatewayReference() === null || $existing->gatewayReference() === '')) {
                $child = $existing;
            } else {
                return $this->noopSettlement($anchor);
            }
        }

        $ctx = new FlowContext(
            amount: $amount,
            idempotencyKey: (string) $effectiveKey,
            params: ['off_session' => true],
            customer: $customerRef !== null ? new Customer($customerRef) : null,
            paymentMethod: $savedPm,
            tenantId: $anchor->tenantId(),
            metadata: $anchor->metadata(),
            gatewayOptions: array_filter([
                'off_session' => true,
                'customer' => $customerRef,
                'payment_method' => $savedPm,
                'confirm' => true,
            ], static fn ($v): bool => $v !== null),
            offSession: true,
        );

        try {
            $response = $driver->createIntent($ctx);
        } catch (PaymentDeclinedException $e) {
            // Mark the renewal row Failed (Created → Failed) and advance dunning.
            // The next attempt uses a NEW key (retry_attempt++), so it does not
            // collide with this Failed row.
            $this->transitioner->applyResult(
                $child,
                new FlowResult(type: FlowResultType::Failed, status: PaymentStatus::Failed),
                isInitiation: false,
                cause: $cause,
            );

            $this->applySubscriptionDunning($subscription, $anchor, $e);

            throw $e;
        } catch (\Throwable $e) {
            // FOLLOW-UP #2: a NON-decline transient failure (GatewayUnavailable on
            // 5xx/timeout, or any unexpected error). This is NOT a decline, so the
            // dunning ladder must NOT advance (retry_attempt stays, so the retry
            // reuses this SAME deterministic key). Release the stranded Created
            // child so that same key is free again and a retry actually re-charges
            // rather than perpetually colliding + no-oping. The schedule is left
            // un-advanced (next_charge_at untouched), so the sweep retries.
            $this->releaseUnchargedChild($child);

            throw $e;
        }

        $resolvedStatus = $response->status() ?? PaymentStatus::Succeeded;

        // FOLLOW-UP #5: only stamp the full amount as captured when the charge
        // actually SUCCEEDED. A driver that returns a non-terminal status
        // (e.g. Processing for a delayed off-session method) has not moved the
        // money yet, so pass through only what it explicitly reported.
        $captured = $resolvedStatus === PaymentStatus::Succeeded
            ? ($response->amountCaptured() ?? $amount)
            : $response->amountCaptured();

        $result = new FlowResult(
            type: $resolvedStatus === PaymentStatus::Succeeded ? FlowResultType::Completed : FlowResultType::Pending,
            status: $resolvedStatus,
            gatewayReference: $response->gatewayReference(),
            amountCaptured: $captured,
            raw: $response,
        );

        $this->transitioner->applyResult($child, $result, isInitiation: true, cause: $cause);

        // FOLLOW-UP #5: advance the schedule ONLY when the renewal reached
        // Succeeded. If the driver returned a non-terminal status (e.g. Processing),
        // leave next_charge_at where it is and let the webhook/reconcile confirm the
        // charge — advancing on an unconfirmed charge would skip a billing period.
        // (A re-sweep before confirmation re-collides on the deterministic key and
        // no-ops against the now-Processing child, so it never double-charges.)
        if ($resolvedStatus === PaymentStatus::Succeeded) {
            // next_charge_at is the model's 'datetime' cast (Illuminate\Support\Carbon),
            // so build the next value with that same type.
            $interval = $this->parsePeriod((string) $subscription->period);
            $base = $subscription->next_charge_at instanceof \DateTimeInterface
                ? Carbon::instance($subscription->next_charge_at)
                : Carbon::now();

            $subscription->period_index = $periodIndex + 1;
            $subscription->retry_attempt = 0;
            $subscription->status = PaymentSubscription::STATUS_ACTIVE;
            $subscription->next_charge_at = $base->add($interval);
            $subscription->save();
        }

        return new PendingPayment($result, $child);
    }

    /**
     * Manually capture a held authorization (book_pay_later confirm). Loads the
     * record by uuid, captures via the driver, applies the resulting ledger +
     * status through the transitioner, and emits PaymentCaptured explicitly so
     * the ->onCapture sugar fires (the automatic map would emit PaymentSucceeded).
     *
     * $amount null => capture the full remaining authorized amount.
     */
    public function capture(string $uuid, ?Money $amount = null): PendingPayment
    {
        return $this->operateOn($uuid, function (PaymentRecord $record, GatewayDriver $driver) use ($amount): FlowResult {
            $reference = $this->requireReference($record);

            $response = $driver->capture($reference, $amount);

            $captured = $response->amountCaptured() ?? $amount ?? $record->amountAuthorized();

            return new FlowResult(
                type: FlowResultType::Completed,
                status: $response->status() ?? PaymentStatus::Succeeded,
                gatewayReference: $response->gatewayReference() ?? $reference,
                amountCaptured: $captured,
                raw: $response,
            );
        }, emit: fn (PaymentRecord $record) => $this->transitioner->emitCaptured($record));
    }

    /**
     * Release (void) an uncaptured authorization → Canceled. Loads by uuid,
     * voids via the driver, and transitions the record.
     */
    public function void(string $uuid): PendingPayment
    {
        return $this->operateOn($uuid, function (PaymentRecord $record, GatewayDriver $driver): FlowResult {
            $reference = $this->requireReference($record);

            $response = $driver->void($reference);

            return new FlowResult(
                type: FlowResultType::Completed,
                status: $response->status() ?? PaymentStatus::Canceled,
                gatewayReference: $response->gatewayReference() ?? $reference,
                raw: $response,
            );
        });
    }

    /**
     * Refund a captured payment (full when $amount is null). The refunded ledger
     * accumulates on the record; the transitioner resolves PartiallyRefunded vs
     * Refunded from the amount ledger.
     */
    public function refund(string $uuid, ?Money $amount = null, ?string $reason = null): PendingPayment
    {
        $capturedResponse = null;

        $pending = $this->operateOn($uuid, function (PaymentRecord $record, GatewayDriver $driver) use ($amount, $reason, &$capturedResponse): FlowResult {
            $reference = $this->requireReference($record);

            $response = $driver->refund($reference, $amount, $reason);
            $capturedResponse = $response;

            // Accumulate onto any prior refunds so partial → full is ledger-driven.
            $incremental = $response->amountRefunded() ?? $amount ?? $record->amountCaptured();
            $cumulative = $record->amountRefunded()->plus($incremental);

            return new FlowResult(
                type: FlowResultType::Completed,
                status: $response->status() ?? PaymentStatus::Refunded,
                gatewayReference: $response->gatewayReference() ?? $reference,
                amountRefunded: $cumulative,
                raw: $response,
            );
        });

        // WAVE 2 item A: the API-path per-refund row, AFTER the transitioner has
        // already applied the amount_refunded aggregate above (operateOn ran
        // applyResult synchronously) — this is purely additive detail.
        if ($capturedResponse !== null) {
            $this->recordRefundRow($pending->payment(), $capturedResponse, $amount, $reason);
        }

        return $pending;
    }

    /**
     * WAVE 2 item A: record a per-refund row from the driver's own refund
     * response, guarded by SchemaFeatures::enabled('refunds'). Best-effort —
     * a response that carries no usable gateway-native refund id (the raw
     * payload's top-level "id") is silently skipped; the authoritative
     * amount_refunded aggregate is never affected either way.
     */
    private function recordRefundRow(PaymentRecord $record, GatewayResponse $response, ?Money $requestedAmount, ?string $reason): void
    {
        if (! $this->schemaEnabled('refunds')) {
            return;
        }

        $reference = $response->get('id');
        $amount = $response->amountRefunded() ?? $requestedAmount;

        if (! is_string($reference) || $reference === '' || $amount === null) {
            return;
        }

        $status = $response->get('status');

        $this->refundSync()->upsert(
            payment: $record,
            gateway: $record->gateway(),
            reference: $reference,
            amount: $amount,
            status: is_string($status) ? $status : null,
            reason: $reason,
            eventId: null,
        );
    }

    /**
     * Charge the deferred balance of a deposit_balance payment off-session, using
     * the saved payment method. DECISION (PHASE2_BRIEF M2): on success charge on
     * the SAME record — move amount_captured up by balance_due, clear balance_due,
     * and emit PaymentBalanceCharged so the ->onBalanceCharged sugar fires.
     *
     * A hard off-session decline surfaces as PaymentDeclinedException from the
     * driver. Because the deposit row is already Succeeded (a legal terminal-money
     * state the frozen state machine will not move to Failed), the failed balance
     * ATTEMPT is recorded as a linked child row (parent_id → the deposit) that
     * transitions Created → Failed and emits PaymentFailed. The exception is then
     * rethrown so the caller sees the decline; the deposit itself stands.
     */
    public function settleBalance(string $uuid, string $cause = 'manual'): PendingPayment
    {
        $record = $this->loadRecord($uuid);
        $driver = $this->gateways->gateway($record->gateway());

        $balanceDue = $record->balanceDue();

        if ($balanceDue === null || $balanceDue->isZero()) {
            // Nothing to settle — return the record as-is.
            return $this->noopSettlement($record);
        }

        // F5: a balance charge is off-session against a SAVED payment method. If
        // the deposit never confirmed + saved one there is nothing to charge —
        // fail loud with an actionable error rather than an opaque Stripe
        // InvalidRequest. The SettleDueBalances sweep catches \Throwable and skips.
        if ($record->savedPaymentMethod() === null) {
            throw new GatewayConfigurationException(
                "Cannot settle balance for [{$uuid}]: no saved payment method; the deposit must ".
                'reach succeeded and save a PM first.',
                ['uuid' => $uuid],
            );
        }

        // F2: atomically CLAIM the settlement so two concurrent settlers (the
        // SettleDueBalances job + an explicit call, or overlapping job runs) can
        // never both charge. A conditional UPDATE that nulls balance_due only when
        // it is still owed; whoever flips the row from a positive value to null
        // (affected === 1) owns the charge. A loser sees affected === 0 → no-op.
        $claimed = $this->claimBalance($record);

        if ($claimed === 0) {
            // Another settler already claimed this balance (or it was cleared
            // between the read and the claim) → do NOT charge again.
            return $this->noopSettlement($this->loadRecord($uuid));
        }

        // We own the settlement; the DB row's balance_due is now null. Mirror that
        // on the in-memory record so a later save() (applyLedgerOnly) does not
        // resurrect the stale value.
        $record->setBalanceDue(null);

        $savedPm = $record->savedPaymentMethod();
        $customerRef = $record->customerReference();

        // DETERMINISTIC per-attempt idempotency key (mirrors chargeSubscription's
        // sub:<uuid>:p<period>:r<retry> discipline): the key rotates ONLY on a genuine
        // decline and is REUSED across a transient/timeout retry, so a lost-response
        // failure — the charge that actually SUCCEEDED at the gateway but whose response
        // never arrived — is DEDUPED on retry instead of double-charging the saved card.
        // The rotation counter is the number of prior DECLINED attempts, each recorded as
        // a Failed child by recordFailedBalanceCharge (never written on the transient
        // path), so a<n> advances on a decline but is stable on a timeout. It also keeps
        // each Failed-child row's own idempotency_key distinct on the single-column unique
        // index (recordFailedBalanceCharge reuses this same key). balance_due is already
        // null (claimed above); a fresh random key on the transient path was the prior bug.
        $attemptKey = $this->gateways->effectiveIdempotencyKey(
            'balance:'.$record->uuid().':a'.$this->failedBalanceChargeCount($record),
            $record->tenantId(),
        );

        $ctx = new FlowContext(
            amount: $balanceDue,
            idempotencyKey: (string) $attemptKey,
            params: ['off_session' => true],
            // Off-session confirmation of a saved PM requires the owning customer;
            // Stripe rejects a bare pm_… + confirm + off_session without it.
            customer: $customerRef !== null ? new Customer($customerRef) : null,
            paymentMethod: $savedPm,
            tenantId: $record->tenantId(),
            metadata: $record->metadata(),
            gatewayOptions: array_filter([
                'off_session' => true,
                'customer' => $customerRef,
                'payment_method' => $savedPm,
                'confirm' => true,
            ], static fn ($v): bool => $v !== null),
            offSession: true,
        );

        try {
            $response = $driver->createIntent($ctx);
        } catch (\Throwable $e) {
            if ($e instanceof PaymentDeclinedException) {
                // Apply the opt-in retry ceiling (which decides whether to keep the
                // balance retryable) and record the failed attempt.
                $this->handleBalanceDecline($record, $balanceDue, $attemptKey, $e, $cause);
            } else {
                // Transport/unexpected failure — the claim already nulled
                // balance_due; RESTORE it so the row stays retryable (unchanged
                // behavior; the ceiling counts only genuine declines).
                $this->restoreBalance($record, $balanceDue);
            }

            throw $e;
        }

        $newCaptured = $record->amountCaptured()->plus($balanceDue);

        $result = new FlowResult(
            type: FlowResultType::Completed,
            status: $response->status() ?? PaymentStatus::Succeeded,
            gatewayReference: $record->gatewayReference(),
            amountCaptured: $newCaptured,
            raw: $response,
        );

        // F6: overlay the ledger WITHOUT re-firing PaymentSucceeded (the deposit is
        // already Succeeded). balance_due is already null (claimed above); only the
        // distinct PaymentBalanceCharged event announces the settlement. $cause is
        // now threaded (Fable's mandate): the SettleDueBalances sweep passes 'job',
        // an explicit call defaults to 'manual'.
        $record->setStatus($result->status);
        $this->transitioner->applyLedgerOnly($record, captured: $newCaptured, cause: $cause);

        $this->transitioner->emitBalanceCharged($record);

        return new PendingPayment($result, $record);
    }

    /**
     * WAVE 3 settlement retry ceiling: handle a declined off-session balance
     * charge. Always records the failed attempt as a linked child row. When the
     * OPT-IN payments.settle_attempts column is present it counts the attempt and,
     * once config('payments.settlement.max_attempts') is reached (or a hard-decline
     * code short-circuits it), STOPS retrying — the claimed balance_due is left
     * null so the sweep no longer picks it up, and PaymentBalanceSettlementExhausted
     * fires. Absent column = exactly today's behavior (always restore, retry forever).
     */
    private function handleBalanceDecline(PaymentRecord $record, Money $balanceDue, ?string $attemptKey, PaymentDeclinedException $e, string $cause): void
    {
        $this->recordFailedBalanceCharge($record, $balanceDue, $attemptKey, $cause);

        if (! $this->settleAttemptsColumnExists()) {
            // Ceiling not installed → today's behavior: keep the balance retryable.
            $this->restoreBalance($record, $balanceDue);

            return;
        }

        $attempts = $this->incrementSettleAttempts($record);

        if ($this->settlementPolicy()->isExhausted($attempts, $e->declineCode())) {
            // Exhausted: DO NOT restore balance_due (the sweep will not retry it);
            // announce the terminal failure so the app can collect another way.
            $this->emitSettlementExhausted($record);

            return;
        }

        // Not exhausted — keep the balance retryable.
        $this->restoreBalance($record, $balanceDue);
    }

    /**
     * Atomically claim the balance settlement via a conditional UPDATE on the
     * concrete model (resolved from config, matching the jobs). Nulls balance_due
     * only when a positive balance is still owed; returns the affected row count
     * (1 = we own it, 0 = another settler beat us or nothing due).
     */
    private function claimBalance(PaymentRecord $record): int
    {
        return $this->balanceQuery()
            ->where('uuid', $record->uuid())
            ->whereNotNull('balance_due')
            ->where('balance_due', '>', 0)
            ->update(['balance_due' => null]);
    }

    /**
     * The number of prior DECLINED balance-settlement attempts for this deposit — one
     * Failed child row per decline (recordFailedBalanceCharge), NEVER written on the
     * transient/timeout path. This is the rotation counter for the deterministic
     * settlement idempotency key: it advances on a genuine decline (so the next attempt
     * is a distinct gateway request + a distinct Failed-child key) but is STABLE across a
     * transient retry (so a lost-response charge dedupes rather than double-charging).
     * Works with OR without the opt-in settle_attempts column, since it counts the durable
     * Failed children directly.
     */
    private function failedBalanceChargeCount(PaymentRecord $record): int
    {
        return $this->balanceQuery()
            ->where('parent_id', $record->id())
            ->where('status', PaymentStatus::Failed->value)
            ->count();
    }

    /**
     * Restore a claimed balance (after a failed/declined charge) so the row stays
     * retryable.
     */
    private function restoreBalance(PaymentRecord $record, Money $balanceDue): void
    {
        $this->balanceQuery()
            ->where('uuid', $record->uuid())
            ->update(['balance_due' => $balanceDue->minorUnits()]);

        // Keep the in-memory record consistent with the persisted restore.
        $record->setBalanceDue($balanceDue);
    }

    /**
     * A fresh query builder on the configured persistence model + connection,
     * mirroring how the scheduled jobs resolve it, for the atomic claim/restore.
     *
     * @return Builder<Model>
     */
    private function balanceQuery()
    {
        /** @var class-string<Model> $class */
        $class = $this->config->get('payments.persistence.model', Payment::class);

        $model = new $class;

        $connection = $this->config->get('payments.persistence.connection');

        if ($connection !== null && is_string($connection)) {
            $model->setConnection($connection);
        }

        return $model->newQuery();
    }

    /**
     * A no-op settlement result: nothing was charged, current status stands.
     * Returns the ANCHOR (whose parent_id is null), so a caller like
     * SettleDueSubscriptions can distinguish it from a real renewal child
     * (parent_id set) and NOT count it as a charge (FOLLOW-UP #2).
     */
    private function noopSettlement(PaymentRecord $record): PendingPayment
    {
        return new PendingPayment(
            new FlowResult(type: FlowResultType::Completed, status: $record->status()),
            $record,
        );
    }

    /**
     * FOLLOW-UP #2: delete a renewal child that never charged — still Created with
     * no gateway reference — after a non-decline transient failure, so its
     * deterministic idempotency key is freed and a retry re-inserts + re-charges
     * rather than perpetually colliding on the unique index. Only ever removes an
     * unclaimed row (a charged/failed child is left intact for audit).
     */
    private function releaseUnchargedChild(PaymentRecord $child): void
    {
        if ($child->status() !== PaymentStatus::Created) {
            return;
        }

        $reference = $child->gatewayReference();

        if ($reference !== null && $reference !== '') {
            return;
        }

        $this->balanceQuery()->where('uuid', $child->uuid())->delete();
    }

    /**
     * Record a failed off-session balance charge as a linked child row
     * (parent_id → the deposit) transitioning Created → Failed, so PaymentFailed
     * is emitted for a real, durable Failed record without illegally moving the
     * Succeeded deposit. The deposit's balance_due is left intact for retry.
     */
    private function recordFailedBalanceCharge(PaymentRecord $deposit, Money $balanceDue, ?string $attemptKey, string $cause = 'manual'): void
    {
        $child = $this->repository->create([
            // The per-attempt key is unique, so repeated declines never collide on
            // the single-column unique index.
            'idempotency_key' => $attemptKey,
            'flow' => $deposit->flow(),
            'gateway' => $deposit->gateway(),
            'strategy' => $deposit->strategy(),
            'status' => PaymentStatus::Created,
            'currency' => $balanceDue->currency(),
            'amount_authorized' => 0,
            'amount_captured' => 0,
            'amount_refunded' => 0,
            'tenant_id' => $deposit->tenantId(),
            'parent_id' => $deposit->id(),
            'metadata' => $deposit->metadata(),
        ]);

        $this->transitioner->applyResult(
            $child,
            new FlowResult(type: FlowResultType::Failed, status: PaymentStatus::Failed),
            isInitiation: false,
            cause: $cause,
        );
    }

    /**
     * WAVE 3: does the payments table carry the opt-in settle_attempts column
     * (published via the subscriptions module)? Its presence activates the
     * settlement retry ceiling; its absence preserves today's behavior exactly.
     */
    private function settleAttemptsColumnExists(): bool
    {
        $model = $this->balanceQuery()->getModel();

        return $model->getConnection()
            ->getSchemaBuilder()
            ->hasColumn($model->getTable(), 'settle_attempts');
    }

    /**
     * Increment (and persist) the deposit row's settle_attempts counter, returning
     * the new total. Only called when the column exists.
     */
    private function incrementSettleAttempts(PaymentRecord $record): int
    {
        $current = (int) ($this->balanceQuery()->where('uuid', $record->uuid())->value('settle_attempts') ?? 0);
        $next = $current + 1;

        $this->balanceQuery()
            ->where('uuid', $record->uuid())
            ->update(['settle_attempts' => $next]);

        return $next;
    }

    /**
     * Advance a subscription's dunning ladder after a declined renewal: bump
     * retry_attempt and either mark it past_due (retryable) or — once the
     * settlement ceiling is hit — cancel it and announce
     * PaymentBalanceSettlementExhausted against the anchor payment.
     */
    private function applySubscriptionDunning(PaymentSubscription $subscription, PaymentRecord $anchor, PaymentDeclinedException $e): void
    {
        $attempts = ((int) $subscription->retry_attempt) + 1;
        $subscription->retry_attempt = $attempts;

        if ($this->settlementPolicy()->isExhausted($attempts, $e->declineCode())) {
            $subscription->status = PaymentSubscription::STATUS_CANCELED;
            $subscription->save();

            $this->emitSettlementExhausted($anchor);

            return;
        }

        $subscription->status = PaymentSubscription::STATUS_PAST_DUE;
        $subscription->save();
    }

    /**
     * Announce a settlement that has exhausted its retry ceiling, after commit.
     */
    private function emitSettlementExhausted(PaymentRecord $record): void
    {
        DB::afterCommit(function () use ($record): void {
            $this->events->dispatch(new PaymentBalanceSettlementExhausted($record));
        });
    }

    private function settlementPolicy(): SettlementPolicy
    {
        return $this->container->make(SettlementPolicy::class);
    }

    /**
     * WAVE 3: create the opt-in payment_subscriptions schedule row for a recurring
     * first charge, anchored to the just-persisted payment. A no-op when the
     * builder did not call ->recurEvery() or the 'subscriptions' module is off.
     */
    private function recordSubscription(PaymentRecord $record, PendingPaymentBuilder $builder, Money $amount): void
    {
        $period = $builder->recurringPeriod();

        if ($period === null || ! $this->schemaEnabled('subscriptions')) {
            return;
        }

        $interval = $this->parsePeriod($period);
        $subject = $builder->subject();

        PaymentSubscription::query()->create([
            'uuid' => (string) Str::orderedUuid(),
            'anchor_payment_id' => $record->id(),
            'customer_reference' => $record->customerReference(),
            'saved_payment_method' => $record->savedPaymentMethod(),
            'amount_minor' => $amount->minorUnits(),
            'currency' => $amount->currency(),
            'period' => $period,
            'next_charge_at' => CarbonImmutable::now()->add($interval),
            'period_index' => 0,
            'retry_attempt' => 0,
            'status' => PaymentSubscription::STATUS_ACTIVE,
            'subject_type' => $subject instanceof Model ? $subject->getMorphClass() : null,
            'subject_id' => $subject instanceof Model ? $subject->getKey() : null,
            'tenant_id' => $record->tenantId(),
            'metadata' => $record->metadata(),
        ]);
    }

    /**
     * Load a subscription by uuid, requiring the 'subscriptions' module.
     */
    private function loadSubscription(string $uuid): PaymentSubscription
    {
        if (! $this->schemaEnabled('subscriptions')) {
            throw new GatewayConfigurationException(
                'The subscriptions module is not installed; enable payments.schema.subscriptions and publish its '.
                'migration (payments:install --with=subscriptions) to use recurring billing.',
                ['subscription' => $uuid],
            );
        }

        $subscription = PaymentSubscription::query()->where('uuid', $uuid)->first();

        if ($subscription === null) {
            throw new GatewayConfigurationException(
                "No subscription found for uuid [{$uuid}].",
                ['subscription' => $uuid],
            );
        }

        return $subscription;
    }

    /**
     * Load an anchor payment row by primary key (the persistence model, matching
     * how the jobs resolve it).
     */
    private function loadRecordById(int|string $id): PaymentRecord
    {
        $record = $this->balanceQuery()->find($id);

        if (! $record instanceof PaymentRecord) {
            throw new GatewayConfigurationException(
                "No anchor payment found for id [{$id}].",
                ['payment_id' => $id],
            );
        }

        return $record;
    }

    /**
     * Parse an ISO-8601 duration (e.g. 'P1M', 'P1Y', 'P7D') into a DateInterval,
     * failing loudly with an actionable config error on a malformed period.
     */
    private function parsePeriod(string $period): \DateInterval
    {
        try {
            return new \DateInterval($period);
        } catch (\Throwable $e) {
            throw new GatewayConfigurationException(
                "Invalid ISO-8601 recurring period [{$period}]; expected e.g. 'P1M', 'P1Y', 'P7D'.",
                ['period' => $period],
                0,
                $e,
            );
        }
    }

    /**
     * Shared manager-operation harness: load by uuid, resolve the driver, run
     * the operation to a FlowResult, apply it (non-initiation) through the
     * transitioner, then optionally emit a distinct lifecycle event. $cause
     * defaults to 'manual' — capture/void/refund are all explicit API calls.
     *
     * @param  callable(PaymentRecord, GatewayDriver): FlowResult  $operation
     * @param  callable(PaymentRecord): void|null  $emit
     */
    private function operateOn(string $uuid, callable $operation, ?callable $emit = null, string $cause = 'manual'): PendingPayment
    {
        $record = $this->loadRecord($uuid);
        $driver = $this->gateways->gateway($record->gateway());

        // WAVE 4.1 (Ruling A): arm the one-shot connected-account scope the
        // capture/void/refund op consumes, so a DIRECT-charge follow-up replays
        // the Stripe-Account header from the persisted connected_account_id. Set
        // UNCONDITIONALLY (including null) so a cached/singleton driver can never
        // leak a previous charge's scope onto an unrelated op.
        if ($driver instanceof SupportsConnectedAccountScoping) {
            $driver->forConnectedAccount($record->connectedAccountId());
        }

        $result = $operation($record, $driver);

        $this->transitioner->applyResult($record, $result, isInitiation: false, cause: $cause);

        if ($emit !== null) {
            $emit($record);
        }

        return new PendingPayment($result, $record);
    }

    /**
     * Load a persisted record by its public uuid or fail with a clear error.
     */
    private function loadRecord(string $uuid): PaymentRecord
    {
        $record = $this->repository->findByUuid($uuid);

        if ($record === null) {
            throw new GatewayConfigurationException(
                "No payment found for uuid [{$uuid}].",
                ['uuid' => $uuid],
            );
        }

        return $record;
    }

    private function requireReference(PaymentRecord $record): string
    {
        $reference = $record->gatewayReference();

        if ($reference === null || $reference === '') {
            throw new GatewayConfigurationException(
                "Payment [{$record->uuid()}] has no gateway reference to operate on.",
                ['uuid' => $record->uuid()],
            );
        }

        return $reference;
    }

    /**
     * Record the off-session saved payment method on the deposit/save_card row from
     * the flow's raw GatewayResponse ('payment_method'). No-op when absent (a plain
     * pay-now / hold has no saved PM). Accepts a bare id string OR an expanded
     * ['id' => ..., 'card' => ...] object so an expanded card hash (when the flow
     * response carries one) can enrich the vault columns; a plain string stays
     * behavior-identical to Wave 1.
     */
    private function recordSavedPaymentMethod(PaymentRecord $record, FlowResult $result): void
    {
        $paymentMethod = $result->raw->get('payment_method');
        $reference = $this->extractPaymentMethodId($paymentMethod);

        if ($reference === null) {
            return;
        }

        $record->setSavedPaymentMethod($reference);
        $this->repository->save($record);

        // WAVE 2 item C: opportunistic customer/PM vault upsert — now delegated to
        // the sole-writer services, passing any expanded card hash so VaultSync
        // fills the previously-null card columns (closes vault-null caveat #2).
        $this->recordVault($record, $reference, $this->cardDetailFrom($reference, $paymentMethod));
    }

    /**
     * WAVE 2 item C (refactored): upsert PaymentCustomer + PaymentMethod from the
     * refs already recorded on the row (customer_reference + the just-saved PM ref)
     * — BEHAVIOR-PRESERVING drop-in over the old private upsertCustomer/
     * upsertPaymentMethod: identical rows, identical (gateway, gateway_reference,
     * tenant_id) uniqueness + adopt-on-violation, now routed THROUGH the
     * sole-writers (CustomerSync::ensureReference / VaultSync::syncSaved) so those
     * services remain the sole writers of their tables. A no-op (per-module) when
     * 'customers'/'vault' are off.
     */
    private function recordVault(PaymentRecord $record, string $paymentMethodReference, ?PaymentMethodResult $detail = null): void
    {
        $customerId = null;
        $customerReference = $record->customerReference();

        if (is_string($customerReference) && $customerReference !== '' && $this->schemaEnabled('customers')) {
            $customerId = $this->container->make(CustomerSync::class)
                ->ensureReference($record->gateway(), $customerReference, $record->tenantId())
                ?->getKey();
        }

        if ($this->schemaEnabled('vault')) {
            $this->container->make(VaultSync::class)->syncSaved($record, $paymentMethodReference, $customerId, $detail);
        }
    }

    /**
     * Normalize an expandable payment_method field (bare id string or expanded
     * ['id' => ...] object) to its id string, or null when absent/unusable.
     */
    private function extractPaymentMethodId(mixed $value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        if (is_array($value) && isset($value['id']) && is_string($value['id']) && $value['id'] !== '') {
            return $value['id'];
        }

        return null;
    }

    /**
     * Build a PaymentMethodResult card detail from an EXPANDED payment_method object
     * ($raw['card'] present) so VaultSync fills brand/last4/exp_month/exp_year/
     * fingerprint. Returns null when the payment_method was a bare id string (the
     * common case) — VaultSync then upserts identity-only, exactly as before.
     */
    private function cardDetailFrom(string $reference, mixed $raw): ?PaymentMethodResult
    {
        if (! is_array($raw)) {
            return null;
        }

        $card = $raw['card'] ?? null;

        if (! is_array($card)) {
            return null;
        }

        $customer = $raw['customer'] ?? null;

        return new PaymentMethodResult(
            reference: $reference,
            type: is_string($raw['type'] ?? null) ? $raw['type'] : 'card',
            brand: is_string($card['brand'] ?? null) ? $card['brand'] : null,
            last4: is_string($card['last4'] ?? null) ? $card['last4'] : null,
            expMonth: is_numeric($card['exp_month'] ?? null) ? (int) $card['exp_month'] : null,
            expYear: is_numeric($card['exp_year'] ?? null) ? (int) $card['exp_year'] : null,
            fingerprint: is_string($card['fingerprint'] ?? null) ? $card['fingerprint'] : null,
            customerReference: is_string($customer) ? $customer : null,
            raw: $raw,
        );
    }

    /**
     * WAVE 2 item B: insert immutable PaymentLineItem rows stashed by the
     * builder's ->withLineItems(), AFTER the payment row persists. Accepted
     * item shape (all optional except amount): type, description, quantity,
     * unit_amount (Money), amount (Money), tax_amount (Money), sellable
     * (Model, morphed), metadata (array). unit_amount falls back to amount
     * when omitted (the migration's unit_amount is NOT nullable — an honest
     * per-unit price only when quantity is 1). A no-op when the builder
     * stashed nothing or the 'line_items' module is off.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function recordLineItems(PaymentRecord $record, array $items): void
    {
        if ($items === [] || ! $this->schemaEnabled('line_items')) {
            return;
        }

        $now = now();
        $rows = [];

        foreach ($items as $item) {
            $unitAmount = $item['unit_amount'] ?? null;
            $amount = $item['amount'] ?? null;
            $taxAmount = $item['tax_amount'] ?? null;
            $sellable = $item['sellable'] ?? null;

            $currency = match (true) {
                $amount instanceof Money => $amount->currency(),
                $unitAmount instanceof Money => $unitAmount->currency(),
                default => $record->currency(),
            };

            // The migration's unit_amount is NOT nullable; when the caller omits
            // it (single-quantity item), fall back to the line's own amount — an
            // honest per-unit price only when quantity is 1, documented on
            // ->withLineItems().
            $resolvedAmount = $amount instanceof Money ? $amount->minorUnits() : 0;
            $resolvedUnitAmount = $unitAmount instanceof Money ? $unitAmount->minorUnits() : $resolvedAmount;

            $rows[] = [
                'uuid' => (string) Str::orderedUuid(),
                'payment_id' => $record->id(),
                'type' => is_string($item['type'] ?? null) ? $item['type'] : null,
                'description' => is_string($item['description'] ?? null) ? $item['description'] : null,
                'quantity' => $item['quantity'] ?? 1,
                'unit_amount' => $resolvedUnitAmount,
                'amount' => $resolvedAmount,
                'currency' => $currency,
                'tax_amount' => $taxAmount instanceof Money ? $taxAmount->minorUnits() : null,
                'sellable_type' => $sellable instanceof Model ? $sellable->getMorphClass() : null,
                'sellable_id' => $sellable instanceof Model ? $sellable->getKey() : null,
                'tenant_id' => $record->tenantId(),
                'metadata' => json_encode($item['metadata'] ?? [], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        PaymentLineItem::query()->insert($rows);
    }

    /**
     * WAVE 2: lazily resolve SchemaFeatures — the constructor arg is optional
     * (see the class-level note) so an un-updated provider binding still
     * compiles; the first call here resolves + memoizes it via the container.
     */
    private function schemaFeatures(): SchemaFeatures
    {
        return $this->schema ??= $this->container->make(SchemaFeatures::class);
    }

    private function schemaEnabled(string $module): bool
    {
        return $this->schemaFeatures()->enabled($module);
    }

    private function refundSync(): RefundSync
    {
        return $this->container->make(RefundSync::class);
    }

    /**
     * Resolve a strategy name to its PaymentFlow instance via the registry seam.
     * In M1 no strategy is registered until M2 self-registers them; a clear
     * configuration error is raised in that case.
     */
    private function resolveStrategy(string $strategyName): PaymentFlow
    {
        $class = $this->gateways->flowClassFor($strategyName);

        if ($class === null) {
            throw new GatewayConfigurationException(
                "No flow strategy registered for [{$strategyName}]. Flow strategies self-register in Milestone 2; ".
                'register one via Payments::registerFlow() or the service provider.',
                ['strategy' => $strategyName],
            );
        }

        /** @var PaymentFlow $flow */
        $flow = $this->container->make($class);

        return $flow;
    }

    private function resolveAmount(PendingPaymentBuilder $builder): Money
    {
        $amount = $builder->amount();

        if ($amount === null) {
            throw new GatewayConfigurationException(
                'A terminal amount verb (charge/hold/deposit) is required before execute().',
                ['flow' => $builder->flowName()],
            );
        }

        return $amount;
    }

    /**
     * The effective customer reference for a builder: the explicit ->customer()
     * when set, else — only under the opt-in config('payments.customers.auto_resolve')
     * — the ->for() owner's existing gateway customer ("cus_...").
     *
     * Fable finding 5 (ratified v2.1 "complete customers" deliverable). The
     * default-false path returns the builder's own reference verbatim (null when
     * unset), so the ledger row + FlowContext are byte-identical to v2.0. The
     * resolve only fires when auto_resolve is true AND the ->for() subject uses
     * Concerns\HasGatewayCustomer AND that owner already has a cus_ (the trait's
     * lookup itself degrades to null when the customers module is off).
     */
    private function resolveEffectiveCustomer(PendingPaymentBuilder $builder): ?string
    {
        $explicit = $builder->customerReference();

        if ($explicit !== null) {
            return $explicit;
        }

        if (filter_var(config('payments.customers.auto_resolve'), FILTER_VALIDATE_BOOLEAN) !== true) {
            return null;
        }

        $subject = $builder->subject();

        if ($subject === null
            || ! in_array(HasGatewayCustomer::class, class_uses_recursive($subject), true)
            || ! method_exists($subject, 'gatewayCustomerId')) {
            return null;
        }

        $gateway = $builder->gatewayOverride() ?? ($builder->flowConfig()['gateway'] ?? null);

        /** @var string|null $reference */
        $reference = $subject->gatewayCustomerId(is_string($gateway) ? $gateway : null);

        return $reference;
    }

    /**
     * @param  array<string, mixed>  $flowConfig
     */
    private function buildContext(
        PendingPaymentBuilder $builder,
        array $flowConfig,
        Money $amount,
        ?string $effectiveKey,
        ?string $tenantId,
        ?string $customerReference = null,
        ?ConnectContext $connect = null,
    ): FlowContext {
        /** @var array<string, mixed> $params */
        $params = $flowConfig['params'] ?? [];

        // v2.1 (B-1): the reserved gateway-options passthrough. Config-only base
        // ('payments.flows.<name>.params.gateway_options'), overlaid builder-wins by
        // ->withGatewayOptions(). The driver already folds FlowContext::$gatewayOptions
        // into the PaymentIntent / Checkout payload, so no driver change is needed.
        /** @var array<string, mixed> $configGatewayOptions */
        $configGatewayOptions = is_array($params['gateway_options'] ?? null) ? $params['gateway_options'] : [];
        // The `+` union keeps the LEFT operand's keys — so the builder wins on conflict.
        $gatewayOptions = $builder->gatewayOptionsInput() + $configGatewayOptions;

        return new FlowContext(
            amount: $amount,
            idempotencyKey: $effectiveKey ?? '',
            params: $params,
            customer: $customerReference !== null ? new Customer($customerReference) : null,
            paymentMethod: $builder->paymentMethodReference(),
            returnUrl: $builder->returnUrlValue(),
            cancelUrl: $builder->cancelUrlValue(),
            tenantId: $tenantId,
            metadata: $builder->metadataArray(),
            gatewayOptions: $gatewayOptions,
            expiresAt: $this->effectiveExpiresAt($builder, $flowConfig),
            balance: $builder->balanceAmount(),
            balanceDueAt: $builder->balanceDueAt(),
            offSession: is_bool($params['off_session'] ?? null) ? $params['off_session'] : null,
            connect: $connect,
        );
    }

    /**
     * The effective auto-void deadline for a hold (v2.1 FIX-A). The builder's
     * explicit ->expiresIn() ALWAYS wins; when it is unset, a manual-capture
     * flow (book_pay_later / authorize_capture) that declares a `hold_for`
     * interval derives the deadline from that interval — so the presets' and
     * config's documented auto-void works CONFIG-ONLY, without the caller having
     * to call ->expiresIn(). Non-hold flows (pay_now / deposit_balance / ...)
     * carry no `hold_for` param, so this returns null for them — byte-identical
     * to v2.0 (and the derived value only matters for a row the ExpireHeldPayments
     * status filter would actually sweep).
     *
     * @param  array<string, mixed>  $flowConfig
     */
    private function effectiveExpiresAt(PendingPaymentBuilder $builder, array $flowConfig): ?\DateTimeInterface
    {
        $explicit = $builder->expiresAt();

        if ($explicit !== null) {
            return $explicit;
        }

        return $this->deriveHoldForExpiry($flowConfig);
    }

    /**
     * Parse a flow's compact `hold_for` interval ('24h', '48h', '90m', '2d',
     * '30s', or a combination like '1d12h') into an absolute now()+interval
     * deadline, mirroring how ->expiresIn() applies its parts. Returns null when
     * the flow declares no `hold_for` (every non-hold flow) or the value is
     * empty / unparseable — so only a manual-capture hold ever gets a derived
     * deadline and everything else stays byte-identical.
     *
     * @param  array<string, mixed>  $flowConfig
     */
    private function deriveHoldForExpiry(array $flowConfig): ?\DateTimeInterface
    {
        $params = is_array($flowConfig['params'] ?? null) ? $flowConfig['params'] : [];
        $holdFor = $params['hold_for'] ?? null;

        if (! is_string($holdFor) || trim($holdFor) === '') {
            return null;
        }

        $seconds = 0;

        if (preg_match_all('/(\d+)\s*([dhms])/i', $holdFor, $matches, PREG_SET_ORDER) === 0) {
            return null;
        }

        foreach ($matches as $part) {
            $value = (int) $part[1];
            $seconds += match (strtolower($part[2])) {
                'd' => $value * 86400,
                'h' => $value * 3600,
                'm' => $value * 60,
                default => $value,
            };
        }

        if ($seconds <= 0) {
            return null;
        }

        return CarbonImmutable::now()->addSeconds($seconds)->toDateTimeImmutable();
    }

    /**
     * Assemble the attribute array for the 'created' ledger row.
     *
     * @param  array<string, mixed>  $flowConfig
     * @return array<string, mixed>
     */
    private function newRowAttributes(
        PendingPaymentBuilder $builder,
        array $flowConfig,
        string $gatewayName,
        string $strategyName,
        Money $amount,
        ?string $effectiveKey,
        ?string $tenantId,
        ?string $customerReference = null,
        ?string $connectedAccountId = null,
    ): array {
        $attributes = [
            'idempotency_key' => $effectiveKey,
            'flow' => $builder->flowName(),
            'gateway' => $gatewayName,
            'strategy' => $strategyName,
            'status' => PaymentStatus::Created,
            'currency' => $amount->currency(),
            'amount_authorized' => 0,
            'amount_captured' => 0,
            'amount_refunded' => 0,
            'tenant_id' => $tenantId,
            'metadata' => $builder->metadataArray(),
            'expires_at' => $this->effectiveExpiresAt($builder, $flowConfig),
            'balance_due' => $builder->balanceAmount()?->minorUnits(),
            'balance_due_at' => $builder->balanceDueAt(),
            // The off-session customer the saved PM will belong to (deposit_balance);
            // recorded up front so settleBalance() can confirm the balance against it.
            // Falls back to the builder's explicit ->customer(); with the opt-in
            // customers.auto_resolve on it is the ->for() owner's resolved cus_.
            'customer_reference' => $customerReference,
            // NOTE: saved_payment_method is the OFF-SESSION PM ref for a
            // deposit_balance balance charge; it is populated by the deposit flow
            // (M2) via setSavedPaymentMethod() after the deposit confirms — NOT the
            // inbound payment method of the current charge (that rides on
            // FlowContext->paymentMethod).
        ];

        // WAVE 4 (Connect charge models): persist the DIRECT-charge acct so
        // capture/void/refund/retrieve/reconcile can replay the Stripe-Account
        // header (the pi_ lives ON the connected account). hasColumn-GUARDED —
        // inert until the connected_accounts module publishes the column, and
        // never set for DESTINATION/SEPARATE (the pi_ is on the platform there).
        if ($connectedAccountId !== null && $connectedAccountId !== '' && $this->connectedAccountColumnExists()) {
            $attributes['connected_account_id'] = $connectedAccountId;
        }

        $subject = $builder->subject();

        if ($subject instanceof Model) {
            $attributes['subject_type'] = $subject->getMorphClass();
            $attributes['subject_id'] = $subject->getKey();
        }

        return $attributes;
    }

    /**
     * WAVE 4: does the payments table carry the opt-in connected_account_id column
     * (published via the connected_accounts module)? Its presence lets a DIRECT
     * charge persist the acct it was created against; its absence makes the write a
     * silent no-op (byte-identical to a no-connect row), mirroring the
     * settle_attempts column guard.
     */
    private function connectedAccountColumnExists(): bool
    {
        $model = $this->balanceQuery()->getModel();

        return $model->getConnection()
            ->getSchemaBuilder()
            ->hasColumn($model->getTable(), 'connected_account_id');
    }

    /**
     * Register the builder's on* callbacks as process-local, payment-scoped
     * one-off listeners. A callback fires only when the dispatched event's
     * PaymentRecord->uuid() matches this payment's uuid, so a concurrent
     * payment's events never trigger it.
     *
     * These listeners are PROCESS-LOCAL and best-effort: they fire for events
     * dispatched in the current process (e.g. a synchronous pay_now), not across
     * requests/jobs. Under long-lived workers (Octane/queue) prefer real,
     * durable listeners for cross-request side effects — do not rely on this sugar.
     */
    private function registerScopedCallbacks(PendingPaymentBuilder $builder, string $scopeUuid): void
    {
        $map = [
            'capture' => PaymentCaptured::class,
            'expiry' => [PaymentCanceled::class, PaymentExpired::class],
            'succeeded' => PaymentSucceeded::class,
            'failed' => PaymentFailed::class,
            'balanceCharged' => PaymentBalanceCharged::class,
        ];

        foreach ($builder->callbackBags() as $hook => $callbacks) {
            if ($callbacks === []) {
                continue;
            }

            $eventClasses = (array) ($map[$hook] ?? []);

            foreach ($eventClasses as $eventClass) {
                foreach ($callbacks as $callback) {
                    $this->listenScoped($eventClass, $scopeUuid, $callback);
                }
            }
        }
    }

    /**
     * @param  class-string  $eventClass
     */
    private function listenScoped(string $eventClass, string $scopeUuid, callable $callback): void
    {
        $this->events->listen($eventClass, function (object $event) use ($scopeUuid, $callback): void {
            if (! $event instanceof PaymentEvent) {
                return;
            }

            if ($event->payment->uuid() !== $scopeUuid) {
                return;
            }

            $callback($event->payment);
        });
    }
}
