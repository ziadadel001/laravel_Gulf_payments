<?php

declare(strict_types=1);

namespace Gulf\Payments;

use Carbon\CarbonImmutable;
use Gulf\Payments\Data\ConnectContext;
use Gulf\Payments\Data\Customer;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\ChargeModel;
use Illuminate\Database\Eloquent\Model;

/**
 * The fluent public builder (ADDENDUM §1) returned by Payments::flow($name).
 *
 * DESIGN RULE: this is a THIN translation layer. It holds no gateway or
 * correctness logic — it only accumulates the fields needed to assemble a
 * FlowContext and registers the on* sugar callbacks. On ->execute() it delegates
 * wholesale to PaymentManager::executeBuilder(). Correctness lives in the flow
 * strategy + driver + state machine, exactly as the SPEC mandates.
 *
 * Setters mutate $this and return it — the "immutable-ish" builder idiom the
 * brief permits.
 */
class PendingPaymentBuilder
{
    /** One of "charge" | "hold" | "deposit" once a terminal amount verb is set. */
    private ?string $amountVerb = null;

    private ?Money $amount = null;

    /** The deferred remainder for the deposit_balance flow. */
    private ?Money $balance = null;

    private ?\DateTimeInterface $expiresAt = null;

    private ?\DateTimeInterface $balanceDueAt = null;

    private ?Model $subject = null;

    private ?string $customer = null;

    private ?string $paymentMethod = null;

    private ?string $currency = null;

    private ?string $idempotencyKey = null;

    /** @var array<string, mixed> */
    private array $metadata = [];

    /**
     * v2.1 (B-1): the reserved gateway-options passthrough set by
     * ->withGatewayOptions(). Merged (builder-wins) over the flow's
     * config('payments.flows.<name>.params.gateway_options') into
     * FlowContext::$gatewayOptions, which the driver already folds into the
     * PaymentIntent / Checkout payload. Empty by default → byte-identical to v2.0.
     *
     * @var array<string, mixed>
     */
    private array $gatewayOptions = [];

    private ?string $returnUrl = null;

    private ?string $cancelUrl = null;

    private ?string $gatewayOverride = null;

    /**
     * WAVE 3: the ISO-8601 recurrence period stashed by ->recurEvery() for the
     * recurring flow. Zero logic here — PaymentManager::executeBuilder creates the
     * opt-in payment_subscriptions schedule row (guarded by SchemaFeatures) after
     * the anchor payment persists.
     */
    private ?string $recurringPeriod = null;

    /**
     * WAVE 4 (Connect charge models): the per-charge ConnectContext assembled by
     * ->directTo() / ->onBehalfOf() / ->transferGroup(). Zero gateway logic here —
     * PaymentManager::executeBuilder threads it into the trailing-nullable
     * FlowContext.$connect (and, for a DIRECT charge, acct-dimensions the
     * idempotency key + persists payments.connected_account_id). Null → the
     * byte-identical no-connect path.
     */
    private ?ConnectContext $connect = null;

    /**
     * WAVE 2 item B: line items stashed verbatim for the opt-in 'line_items'
     * module. Zero logic here — PaymentManager::executeBuilder inserts the
     * rows AFTER the payment row persists, guarded by SchemaFeatures.
     *
     * @var list<array<string, mixed>>
     */
    private array $lineItems = [];

    /**
     * on* sugar callback bags, keyed by lifecycle hook. Each is an ordered list
     * of callables registered as process-local, payment-scoped one-off listeners
     * by the manager BEFORE initiate() runs.
     *
     * @var array<string, list<callable>>
     */
    private array $callbacks = [
        'capture' => [],
        'expiry' => [],
        'succeeded' => [],
        'failed' => [],
        'balanceCharged' => [],
    ];

    /**
     * @param  array<string, mixed>  $flowConfig  The resolved config('payments.flows.<name>') block.
     */
    public function __construct(
        private readonly PaymentManager $manager,
        private readonly string $flowName,
        private readonly array $flowConfig,
    ) {}

    // --- Terminal amount verbs ----------------------------------------------

    /**
     * Pay-now amount (create + confirm).
     */
    public function charge(Money $amount): static
    {
        $this->amount = $amount;
        $this->amountVerb = 'charge';

        return $this;
    }

    /**
     * Authorize/hold amount — funds held, customer not charged until capture.
     */
    public function hold(Money $amount): static
    {
        $this->amount = $amount;
        $this->amountVerb = 'hold';

        return $this;
    }

    /**
     * Deposit amount charged now (deposit_balance flow).
     */
    public function deposit(Money $amount): static
    {
        $this->amount = $amount;
        $this->amountVerb = 'deposit';

        return $this;
    }

    /**
     * The remaining balance charged later (deposit_balance flow).
     */
    public function balance(Money $amount): static
    {
        $this->balance = $amount;

        return $this;
    }

    // --- Timing --------------------------------------------------------------

    /**
     * Set the hold / hosted-session deadline as now() + the given interval.
     * Named args match the ADDENDUM (->expiresIn(hours: 24)).
     */
    public function expiresIn(int $hours = 0, int $minutes = 0, int $days = 0, int $seconds = 0): static
    {
        $this->expiresAt = CarbonImmutable::now()
            ->addDays($days)
            ->addHours($hours)
            ->addMinutes($minutes)
            ->addSeconds($seconds)
            ->toDateTimeImmutable();

        return $this;
    }

    /**
     * When to auto-settle the deferred balance (deposit_balance flow). Accepts a
     * DateInterval, an absolute DateTimeInterface, or an integer count of seconds.
     */
    public function settleBalanceAfter(\DateInterval|\DateTimeInterface|int $after): static
    {
        if ($after instanceof \DateTimeInterface) {
            $this->balanceDueAt = $after;

            return $this;
        }

        $base = CarbonImmutable::now();

        $this->balanceDueAt = is_int($after)
            ? $base->addSeconds($after)->toDateTimeImmutable()
            : $base->add($after)->toDateTimeImmutable();

        return $this;
    }

    // --- Optional context ----------------------------------------------------

    /**
     * Attach a polymorphic subject (order / booking) to the ledger row.
     */
    public function for(Model $subject): static
    {
        $this->subject = $subject;

        return $this;
    }

    public function customer(string $reference): static
    {
        $this->customer = $reference;

        return $this;
    }

    public function paymentMethod(string $paymentMethod): static
    {
        $this->paymentMethod = $paymentMethod;

        return $this;
    }

    public function currency(string $currency): static
    {
        $this->currency = strtoupper($currency);

        return $this;
    }

    public function idempotencyKey(string $key): static
    {
        $this->idempotencyKey = $key;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function metadata(array $metadata): static
    {
        $this->metadata = array_merge($this->metadata, $metadata);

        return $this;
    }

    /**
     * v2.1 (B-1): the config-free escape hatch for gateway-specific request
     * fields (e.g. receipt_email, statement_descriptor(_suffix), description,
     * payment_method_types, Checkout customer_email / allow_promotion_codes).
     * These merge (builder-wins) over the flow's config
     * ('payments.flows.<name>.params.gateway_options') into
     * FlowContext::$gatewayOptions, which the active driver folds into the
     * gateway payload verbatim. Bounded, documented-unportable by design: keys
     * pass through untranslated, so the shape is gateway-specific.
     *
     * @param  array<string, mixed>  $options
     */
    public function withGatewayOptions(array $options): static
    {
        $this->gatewayOptions = array_merge($this->gatewayOptions, $options);

        return $this;
    }

    public function returnUrl(string $url): static
    {
        $this->returnUrl = $url;

        return $this;
    }

    public function cancelUrl(string $url): static
    {
        $this->cancelUrl = $url;

        return $this;
    }

    /**
     * Override the flow's configured gateway (default from config).
     */
    public function via(string $gateway): static
    {
        $this->gatewayOverride = $gateway;

        return $this;
    }

    // --- WAVE 4: Connect charge-model verbs ----------------------------------
    //
    // Each assembles a Data\ConnectContext and threads it (at build time) into the
    // trailing-nullable FlowContext.$connect. NO new flow classes: a Connect charge
    // is the SAME PaymentIntent lifecycle as pay_now / book_pay_later / pay_link,
    // with different request params chosen at RUNTIME by the verb (config carries no
    // logic). The charge model is gated at boot by ConfigValidator when a flow is
    // marked connect-capable.

    /**
     * DIRECT charge: the PaymentIntent lives ON the connected account (the seller
     * is merchant-of-record). Emits application_fee_amount + the Stripe-Account
     * header, and persists payments.connected_account_id so capture/void/refund/
     * retrieve follow-ups replay that header.
     */
    public function directTo(string $accountReference, Money $fee): static
    {
        $this->connect = new ConnectContext(
            accountId: $accountReference,
            model: ChargeModel::Direct,
            applicationFee: $fee,
            transferGroup: $this->connect?->transferGroup,
        );

        return $this;
    }

    /**
     * DESTINATION charge: the PaymentIntent lives on the PLATFORM (platform is
     * merchant-of-record) and funds settle to the connected account. Emits
     * transfer_data[destination] (+ optional transfer amount) + on_behalf_of +
     * application_fee_amount, and sends NO Stripe-Account header — so
     * connected_account_id is NOT persisted (no header replay is ever needed).
     */
    public function onBehalfOf(string $accountReference, Money $transferTo, ?Money $fee = null): static
    {
        $this->connect = new ConnectContext(
            accountId: $accountReference,
            model: ChargeModel::Destination,
            applicationFee: $fee,
            onBehalfOf: $accountReference,
            transferAmount: $transferTo,
            transferGroup: $this->connect?->transferGroup,
        );

        return $this;
    }

    /**
     * Tag a charge with a transfer_group (for separate charges + transfers). On its
     * own this is the SEPARATE model — a NORMAL platform charge tagged with the
     * group (creating the transfer is a Wave-5 manager op). Combined with
     * ->directTo()/->onBehalfOf() it merely stamps the group onto that model.
     */
    public function transferGroup(string $group): static
    {
        $existing = $this->connect;

        // Standalone (no ->directTo()/->onBehalfOf() yet): the SEPARATE model — a
        // normal platform charge with no account at charge time (the transfer op is
        // Wave 5), so accountId is empty.
        if ($existing === null) {
            $this->connect = new ConnectContext(
                accountId: '',
                model: ChargeModel::SeparateTransfer,
                transferGroup: $group,
            );

            return $this;
        }

        // Combined with a prior verb: stamp the group onto that existing model.
        $this->connect = new ConnectContext(
            accountId: $existing->accountId,
            model: $existing->model,
            applicationFee: $existing->applicationFee,
            onBehalfOf: $existing->onBehalfOf,
            transferAmount: $existing->transferAmount,
            transferGroup: $group,
        );

        return $this;
    }

    /**
     * WAVE 3: stash the recurrence period (ISO-8601 duration, e.g. 'P1M', 'P1Y')
     * for the recurring flow. Pure sugar — this only stores the string; when the
     * 'subscriptions' module is installed PaymentManager::executeBuilder anchors a
     * payment_subscriptions schedule row to the first charge. On any other flow (or
     * with the module off) it is simply ignored.
     */
    public function recurEvery(string $period): static
    {
        $this->recurringPeriod = $period;

        return $this;
    }

    /**
     * WAVE 2 item B: stash an immutable charge-time line-item snapshot for the
     * opt-in 'line_items' module. Pure sugar — this method just stores the
     * array; PaymentManager::executeBuilder does the (guarded) insert after
     * the payment row persists. Accepted item shape (all optional except an
     * amount): type, description, quantity, unit_amount (Money), amount
     * (Money), tax_amount (Money), sellable (Model, morphed), metadata (array).
     * unit_amount falls back to amount when omitted (an honest per-unit price
     * only when quantity is 1 — the migration's unit_amount is NOT nullable).
     *
     * The item shape is validated HERE, before execute() persists any row: each
     * item's 'amount' must be a Money, and any 'metadata' must be JSON-encodable.
     * A 0-amount row from a missing/non-Money amount, or a JSON_THROW_ON_ERROR
     * abort mid-insert (which would strand a Created payment row), are thus
     * rejected up front rather than after the payment row is written.
     *
     * @param  list<array<string, mixed>>  $items
     *
     * @throws \InvalidArgumentException when an item's amount is not a Money or its metadata is not JSON-encodable.
     */
    public function withLineItems(array $items): static
    {
        foreach ($items as $index => $item) {
            if (! (($item['amount'] ?? null) instanceof Money)) {
                throw new \InvalidArgumentException(
                    "withLineItems(): item [{$index}] must include an 'amount' that is a ".Money::class.' instance.'
                );
            }

            if (array_key_exists('metadata', $item)) {
                try {
                    json_encode($item['metadata'], JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    throw new \InvalidArgumentException(
                        "withLineItems(): item [{$index}] has metadata that cannot be JSON-encoded: {$e->getMessage()}",
                        0,
                        $e,
                    );
                }
            }
        }

        $this->lineItems = $items;

        return $this;
    }

    // --- on* sugar -----------------------------------------------------------
    //
    // Each registers a PROCESS-LOCAL, payment-scoped one-off listener on the
    // matching domain event (the manager wires these before initiate()). They
    // fire only for events dispatched in the CURRENT process — great for a
    // synchronous pay_now confirmation. For durable cross-request/job side
    // effects (a capture in a later request) attach a real queued listener; the
    // domain events remain the source of truth. This limitation is by design.

    public function onCapture(callable $callback): static
    {
        $this->callbacks['capture'][] = $callback;

        return $this;
    }

    public function onExpiry(callable $callback): static
    {
        $this->callbacks['expiry'][] = $callback;

        return $this;
    }

    public function onSucceeded(callable $callback): static
    {
        $this->callbacks['succeeded'][] = $callback;

        return $this;
    }

    public function onFailed(callable $callback): static
    {
        $this->callbacks['failed'][] = $callback;

        return $this;
    }

    public function onBalanceCharged(callable $callback): static
    {
        $this->callbacks['balanceCharged'][] = $callback;

        return $this;
    }

    // --- Terminal ------------------------------------------------------------

    /**
     * Assemble the FlowContext and run the flow. Persists the 'created' row
     * before the gateway call (SPEC §5.4) inside the manager, returns the result.
     */
    public function execute(): PendingPayment
    {
        return $this->manager->executeBuilder($this);
    }

    // --- Read accessors for the manager (the builder stays logic-free) -------

    public function flowName(): string
    {
        return $this->flowName;
    }

    /**
     * @return array<string, mixed>
     */
    public function flowConfig(): array
    {
        return $this->flowConfig;
    }

    public function amountVerb(): ?string
    {
        return $this->amountVerb;
    }

    public function amount(): ?Money
    {
        return $this->amount;
    }

    public function balanceAmount(): ?Money
    {
        return $this->balance;
    }

    public function expiresAt(): ?\DateTimeInterface
    {
        return $this->expiresAt;
    }

    public function balanceDueAt(): ?\DateTimeInterface
    {
        return $this->balanceDueAt;
    }

    public function subject(): ?Model
    {
        return $this->subject;
    }

    public function customerReference(): ?string
    {
        return $this->customer;
    }

    public function customerObject(): ?Customer
    {
        return $this->customer === null ? null : new Customer($this->customer);
    }

    public function paymentMethodReference(): ?string
    {
        return $this->paymentMethod;
    }

    public function currencyCode(): ?string
    {
        return $this->currency;
    }

    public function idempotencyKeyInput(): ?string
    {
        return $this->idempotencyKey;
    }

    /**
     * @return array<string, mixed>
     */
    public function metadataArray(): array
    {
        return $this->metadata;
    }

    /**
     * The gateway-options passthrough set by ->withGatewayOptions(), or [].
     *
     * @return array<string, mixed>
     */
    public function gatewayOptionsInput(): array
    {
        return $this->gatewayOptions;
    }

    public function returnUrlValue(): ?string
    {
        return $this->returnUrl;
    }

    public function cancelUrlValue(): ?string
    {
        return $this->cancelUrl;
    }

    public function gatewayOverride(): ?string
    {
        return $this->gatewayOverride;
    }

    /**
     * The ISO-8601 recurrence period set by ->recurEvery(), or null.
     */
    public function recurringPeriod(): ?string
    {
        return $this->recurringPeriod;
    }

    /**
     * The per-charge ConnectContext set by ->directTo()/->onBehalfOf()/
     * ->transferGroup(), or null on the byte-identical no-connect path.
     */
    public function connectContext(): ?ConnectContext
    {
        return $this->connect;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function lineItems(): array
    {
        return $this->lineItems;
    }

    /**
     * @return array<string, list<callable>>
     */
    public function callbackBags(): array
    {
        return $this->callbacks;
    }
}
