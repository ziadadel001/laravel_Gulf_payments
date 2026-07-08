<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Gulf\Payments\Concerns\HasPaymentsConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Optional module model: payment_subscriptions (module 'subscriptions', Wave 3).
 *
 * The recurring schedule + dunning state behind the RecurringFlow. Each renewal
 * is charged by PaymentManager::chargeSubscription() as a NORMAL payments row
 * (parent_id -> the anchor payment), so refund/void/dispute work unchanged on a
 * renewal; this row only holds the schedule, the saved off-session PM/customer,
 * the amount, and the dunning counters.
 *
 * period_index counts SUCCESSFULLY charged periods; it (plus retry_attempt) makes
 * each renewal charge's idempotency key deterministic yet retry-distinct, so a
 * concurrent duplicate of the same attempt de-dupes while a genuine dunning retry
 * re-attempts the card.
 *
 * @property int $id
 * @property string $uuid
 * @property int $anchor_payment_id
 * @property ?string $customer_reference
 * @property ?string $saved_payment_method
 * @property int $amount_minor
 * @property string $currency
 * @property string $period
 * @property ?Carbon $next_charge_at
 * @property int $period_index
 * @property int $retry_attempt
 * @property string $status
 * @property ?string $subject_type
 * @property int|string|null $subject_id
 * @property ?string $tenant_id
 * @property array<string, mixed>|null $metadata
 */
class PaymentSubscription extends Model
{
    use HasPaymentsConnection;

    public const STATUS_ACTIVE = 'active';

    public const STATUS_PAST_DUE = 'past_due';

    public const STATUS_CANCELED = 'canceled';

    protected $table = 'payment_subscriptions';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'anchor_payment_id' => 'integer',
            'amount_minor' => 'integer',
            'period_index' => 'integer',
            'retry_attempt' => 'integer',
            'next_charge_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    /**
     * The anchor payment this subscription descends from (its first charge).
     *
     * @return BelongsTo<Payment, $this>
     */
    public function anchorPayment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'anchor_payment_id');
    }

    /**
     * The polymorphic subject (customer / account) this subscription bills.
     *
     * @return MorphTo<Model, $this>
     */
    public function subject(): MorphTo
    {
        return $this->morphTo();
    }
}
