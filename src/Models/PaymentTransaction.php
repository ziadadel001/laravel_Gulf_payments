<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Gulf\Payments\Concerns\HasPaymentsConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Optional module model: payment_transactions (module 'ledger').
 *
 * Tier-A append-only single-entry money-movement projection. Amount is SIGNED
 * minor units (+capture, -refund). NEVER the authority for the payments
 * aggregates — a pure projection written by the PaymentTransitioner.
 *
 * @property int $id
 * @property string $uuid
 * @property int $payment_id
 * @property string $type
 * @property int $amount
 * @property string $currency
 * @property ?string $gateway
 * @property ?string $gateway_reference
 * @property ?string $event_id
 * @property ?Carbon $occurred_at
 * @property ?string $tenant_id
 */
class PaymentTransaction extends Model
{
    use HasPaymentsConnection;

    protected $table = 'payment_transactions';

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
            'occurred_at' => 'datetime',
        ];
    }

    /**
     * The payment whose money movement this row records.
     *
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }
}
