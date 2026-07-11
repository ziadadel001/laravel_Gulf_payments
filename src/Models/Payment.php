<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Database\Factories\PaymentFactory;
use Gulf\Payments\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * The default Eloquent implementation of Contracts\PaymentRecord — the owned
 * 'payments' ledger row.
 *
 * Amounts persist as integer minor units but are exchanged across the contract
 * as Data\Money (currency-safe). Status casts to the PaymentStatus enum and
 * metadata to an array. The setters mutate attributes only; the repository /
 * transitioner is responsible for save() — the model never auto-persists.
 *
 * @property int $id
 * @property string $uuid
 * @property ?string $idempotency_key
 * @property string $flow
 * @property string $gateway
 * @property string $strategy
 * @property ?string $gateway_reference
 * @property PaymentStatus $status
 * @property string $currency
 * @property int $amount_authorized
 * @property int $amount_captured
 * @property int $amount_refunded
 * @property ?string $subject_type
 * @property int|string|null $subject_id
 * @property ?string $tenant_id
 * @property ?Carbon $last_event_at
 * @property array<string, mixed>|null $metadata
 * @property ?Carbon $expires_at
 * @property ?int $balance_due
 * @property ?Carbon $balance_due_at
 * @property ?string $saved_payment_method
 * @property ?string $customer_reference
 * @property ?int $parent_id
 * @property ?string $connected_account_id
 */
class Payment extends Model implements PaymentRecord
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    protected $table = 'payments';

    /**
     * Mass assignment is open; all writes flow through the repository / builder,
     * which control the attribute set. The primary key and timestamps remain
     * guarded by Eloquent itself.
     *
     * @var list<string>
     */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => PaymentStatus::class,
            'amount_authorized' => 'integer',
            'amount_captured' => 'integer',
            'amount_refunded' => 'integer',
            'balance_due' => 'integer',
            'parent_id' => 'integer',
            'metadata' => 'array',
            'last_event_at' => 'datetime',
            'expires_at' => 'datetime',
            'balance_due_at' => 'datetime',
        ];
    }

    // --- Relations -----------------------------------------------------------

    /**
     * The polymorphic subject (order / booking) this payment settles.
     *
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The deposit row a balance-charge row descends from (deposit_balance flow).
     *
     * @return BelongsTo<self, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    // --- Wave-2 optional-module relations ------------------------------------
    //
    // Read-only convenience relations onto the opt-in universal-schema tables.
    // They add NO columns to the payments table and are pure reads. Each one
    // only resolves when the matching module is installed (its table exists);
    // querying a relation whose module table is absent raises the usual
    // "no such table" — guard with app(SchemaFeatures::class)->enabled('<module>')
    // (or eager-load only when the module is on). Defining the methods is always
    // safe; only touching the query hits the DB.

    /**
     * Per-refund rows (module 'refunds').
     *
     * @return HasMany<PaymentRefund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class, 'payment_id');
    }

    /**
     * Chargeback rows (module 'disputes').
     *
     * @return HasMany<PaymentDispute, $this>
     */
    public function disputes(): HasMany
    {
        return $this->hasMany(PaymentDispute::class, 'payment_id');
    }

    /**
     * Immutable line-item snapshot rows (module 'line_items').
     *
     * @return HasMany<PaymentLineItem, $this>
     */
    public function lineItems(): HasMany
    {
        return $this->hasMany(PaymentLineItem::class, 'payment_id');
    }

    /**
     * Tier-A money-movement projection rows (module 'ledger').
     *
     * @return HasMany<PaymentTransaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(PaymentTransaction::class, 'payment_id');
    }

    /**
     * Immutable status-timeline rows (module 'audit').
     *
     * @return HasMany<PaymentStatusTransition, $this>
     */
    public function statusTransitions(): HasMany
    {
        return $this->hasMany(PaymentStatusTransition::class, 'payment_id');
    }

    /**
     * The gateway customer this payment used, matched on the stored
     * customer_reference (module 'customers'). Read-only convenience.
     *
     * @return BelongsTo<PaymentCustomer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(PaymentCustomer::class, 'customer_reference', 'gateway_reference');
    }

    /**
     * The vaulted payment method this payment saved, matched on the stored
     * saved_payment_method reference (module 'vault'). Read-only convenience.
     *
     * @return BelongsTo<PaymentMethod, $this>
     */
    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class, 'saved_payment_method', 'gateway_reference');
    }

    // --- WAVE 3 item C: ops/DX query scopes -----------------------------------
    //
    // Pure read-only WHERE-clause sugar over the existing owned columns — no
    // new columns, no correctness logic (that stays in the state machine /
    // transitioner). These mirror the exact definitions payments:doctor's
    // production rules already use, so a scope and a doctor warning never
    // disagree about what "stuck" or "expiring soon" means.

    /**
     * Rows whose status has an outgoing edge in the state machine (i.e. not
     * refunded/failed/canceled/expired).
     *
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    public function scopeNonTerminal(Builder $query): Builder
    {
        $terminal = array_map(
            static fn (PaymentStatus $status): string => $status->value,
            array_values(array_filter(
                PaymentStatus::cases(),
                static fn (PaymentStatus $status): bool => $status->isTerminal(),
            )),
        );

        return $query->whereNotIn('status', $terminal);
    }

    /**
     * Non-terminal rows created more than $thresholdMinutes ago (default
     * config('payments.doctor.thresholds.stuck_minutes', 120)) — a payment the
     * webhook + reconcile safety net both appear to have missed.
     *
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    public function scopeStuck(Builder $query, ?int $thresholdMinutes = null): Builder
    {
        $threshold = $thresholdMinutes ?? (int) config('payments.doctor.thresholds.stuck_minutes', 120);

        return $query->nonTerminal()->where('created_at', '<=', Carbon::now()->subMinutes($threshold));
    }

    /**
     * Authorized/requires_capture holds whose expires_at falls within the next
     * $windowMinutes (default config('payments.doctor.thresholds.expiring_holds_window_minutes', 60)) —
     * Jobs\ExpireHeldPayments is about to void/cancel these.
     *
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    public function scopeExpiringSoon(Builder $query, ?int $windowMinutes = null): Builder
    {
        $window = $windowMinutes ?? (int) config('payments.doctor.thresholds.expiring_holds_window_minutes', 60);

        return $query
            ->whereIn('status', [PaymentStatus::Authorized->value, PaymentStatus::RequiresCapture->value])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', Carbon::now()->addMinutes($window));
    }

    /**
     * deposit_balance rows with a positive balance_due whose balance_due_at has
     * already passed — Jobs\SettleDueBalances' backlog.
     *
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    public function scopeDueForSettlement(Builder $query): Builder
    {
        return $query
            ->whereNotNull('balance_due')
            ->where('balance_due', '>', 0)
            ->whereNotNull('balance_due_at')
            ->where('balance_due_at', '<=', Carbon::now());
    }

    /**
     * Rows attached to the given polymorphic subject (order/booking/etc).
     *
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    public function scopeForSubject(Builder $query, Model $subject): Builder
    {
        return $query
            ->where('subject_type', $subject->getMorphClass())
            ->where('subject_id', $subject->getKey());
    }

    /**
     * Failed child rows descending from the given parent (deposit_balance's
     * failed-off-session-balance-attempt pattern — PaymentManager::
     * recordFailedBalanceCharge()). Accepts a parent Payment, a PaymentRecord,
     * or a raw parent id.
     *
     * @param  Builder<Payment>  $query
     * @return Builder<Payment>
     */
    public function scopeFailedChildrenOf(Builder $query, PaymentRecord|Model|int|string $parent): Builder
    {
        $parentId = match (true) {
            $parent instanceof Model => $parent->getKey(),
            $parent instanceof PaymentRecord => $parent->id(),
            default => $parent,
        };

        return $query
            ->where('parent_id', $parentId)
            ->where('status', PaymentStatus::Failed->value);
    }

    // --- Contracts\PaymentRecord --------------------------------------------

    public function id(): int|string|null
    {
        return $this->getKey();
    }

    public function uuid(): string
    {
        return (string) $this->uuid;
    }

    public function status(): PaymentStatus
    {
        return $this->status;
    }

    public function setStatus(PaymentStatus $status): void
    {
        $this->status = $status;
    }

    public function currency(): string
    {
        return (string) $this->currency;
    }

    public function amountAuthorized(): Money
    {
        return Money::ofMinor((int) $this->amount_authorized, $this->currency());
    }

    public function setAmountAuthorized(Money $amount): void
    {
        $this->amount_authorized = $amount->minorUnits();
    }

    public function amountCaptured(): Money
    {
        return Money::ofMinor((int) $this->amount_captured, $this->currency());
    }

    public function setAmountCaptured(Money $amount): void
    {
        $this->amount_captured = $amount->minorUnits();
    }

    public function amountRefunded(): Money
    {
        return Money::ofMinor((int) $this->amount_refunded, $this->currency());
    }

    public function setAmountRefunded(Money $amount): void
    {
        $this->amount_refunded = $amount->minorUnits();
    }

    public function idempotencyKey(): ?string
    {
        return $this->idempotency_key;
    }

    public function gatewayReference(): ?string
    {
        return $this->gateway_reference;
    }

    public function setGatewayReference(?string $reference): void
    {
        $this->gateway_reference = $reference;
    }

    public function flow(): string
    {
        return (string) $this->flow;
    }

    public function gateway(): string
    {
        return (string) $this->gateway;
    }

    public function strategy(): string
    {
        return (string) $this->strategy;
    }

    public function tenantId(): ?string
    {
        return $this->tenant_id;
    }

    public function lastEventAt(): ?\DateTimeInterface
    {
        return $this->last_event_at;
    }

    public function setLastEventAt(?\DateTimeInterface $at): void
    {
        $this->last_event_at = $at === null ? null : Carbon::instance($at);
    }

    /**
     * @return array<string, mixed>
     */
    public function metadata(): array
    {
        return $this->metadata ?? [];
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function setMetadata(array $metadata): void
    {
        $this->metadata = $metadata;
    }

    public function expiresAt(): ?\DateTimeInterface
    {
        return $this->expires_at;
    }

    public function setExpiresAt(?\DateTimeInterface $at): void
    {
        $this->expires_at = $at === null ? null : Carbon::instance($at);
    }

    public function balanceDue(): ?Money
    {
        return $this->balance_due === null
            ? null
            : Money::ofMinor((int) $this->balance_due, $this->currency());
    }

    public function setBalanceDue(?Money $amount): void
    {
        $this->balance_due = $amount?->minorUnits();
    }

    public function balanceDueAt(): ?\DateTimeInterface
    {
        return $this->balance_due_at;
    }

    public function setBalanceDueAt(?\DateTimeInterface $at): void
    {
        $this->balance_due_at = $at === null ? null : Carbon::instance($at);
    }

    public function savedPaymentMethod(): ?string
    {
        return $this->saved_payment_method;
    }

    public function setSavedPaymentMethod(?string $paymentMethod): void
    {
        $this->saved_payment_method = $paymentMethod;
    }

    public function customerReference(): ?string
    {
        return $this->customer_reference;
    }

    public function setCustomerReference(?string $customerReference): void
    {
        $this->customer_reference = $customerReference;
    }

    public function parentId(): int|string|null
    {
        return $this->parent_id;
    }

    public function setParentId(int|string|null $parentId): void
    {
        $this->parent_id = $parentId === null ? null : (int) $parentId;
    }

    /**
     * The direct-charge connected-account identity (opt-in connected_accounts
     * module column). PER-CALL hasColumn-guarded: on a table lacking the column
     * (module un-published) this reads null rather than raising a missing-column
     * error, mirroring PaymentConnectedAccount::isDeauthorized (R1 lesson). Null
     * on no-connect and DESTINATION-charge rows; set only for DIRECT charges.
     */
    public function connectedAccountId(): ?string
    {
        if (! $this->connectedAccountIdColumnExists()) {
            return null;
        }

        $value = $this->connected_account_id;

        return $value === null ? null : (string) $value;
    }

    /**
     * Whether the opt-in payments.connected_account_id column has been published
     * (connected_accounts module). Probed per call so a partial/un-migrated table
     * degrades to null rather than fataling.
     */
    private function connectedAccountIdColumnExists(): bool
    {
        return $this->getConnection()
            ->getSchemaBuilder()
            ->hasColumn($this->getTable(), 'connected_account_id');
    }

    // --- Factory -------------------------------------------------------------

    protected static function newFactory(): PaymentFactory
    {
        return PaymentFactory::new();
    }
}
