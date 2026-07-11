<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Gulf\Payments\Concerns\HasPaymentsConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Optional module model: payment_disputes (module 'disputes').
 *
 * Chargeback lifecycle with evidence deadline and outcome. Payment status
 * semantics are unchanged; this row carries the detail dispute.updated/closed
 * currently drops.
 *
 * @property int $id
 * @property string $uuid
 * @property int $payment_id
 * @property string $gateway
 * @property string $gateway_reference
 * @property int $amount
 * @property string $currency
 * @property ?string $status
 * @property ?Carbon $evidence_due_at
 * @property ?Carbon $opened_at
 * @property ?Carbon $resolved_at
 * @property ?string $reason
 * @property ?array<array-key, mixed> $raw
 * @property ?string $event_id
 * @property ?string $tenant_id
 */
class PaymentDispute extends Model
{
    use HasPaymentsConnection;

    protected $table = 'payment_disputes';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payment_id' => 'integer',
            'amount' => 'integer',
            'evidence_due_at' => 'datetime',
            'opened_at' => 'datetime',
            'resolved_at' => 'datetime',
            'raw' => 'array',
        ];
    }

    /**
     * The payment this dispute was opened against.
     *
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }
}
