<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Gulf\Payments\Concerns\HasPaymentsConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Optional module model: payment_status_transitions (module 'audit').
 *
 * Immutable audit timeline of every applied status change with cause and actor,
 * written at the PaymentTransitioner choke point inside the same afterCommit
 * envelope.
 *
 * @property int $id
 * @property int $payment_id
 * @property ?string $from_status
 * @property string $to_status
 * @property ?string $cause
 * @property ?int $event_id
 * @property ?string $actor
 * @property ?int $amount_captured_after
 * @property ?int $amount_refunded_after
 * @property ?Carbon $occurred_at
 * @property ?string $tenant_id
 */
class PaymentStatusTransition extends Model
{
    use HasPaymentsConnection;

    protected $table = 'payment_status_transitions';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payment_id' => 'integer',
            'event_id' => 'integer',
            'amount_captured_after' => 'integer',
            'amount_refunded_after' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    /**
     * The payment whose status timeline this row belongs to.
     *
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    /**
     * The webhook event that caused this transition (webhook cause only).
     *
     * @return BelongsTo<WebhookEvent, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(WebhookEvent::class, 'event_id');
    }
}
