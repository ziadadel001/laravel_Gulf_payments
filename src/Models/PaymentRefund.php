<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Gulf\Payments\Concerns\HasPaymentsConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Optional module model: payment_refunds (module 'refunds').
 *
 * One row per individual gateway refund, additive beside the authoritative
 * amount_refunded aggregate on the payments row.
 *
 * @property int $id
 * @property string $uuid
 * @property int $payment_id
 * @property string $gateway
 * @property string $gateway_reference
 * @property int $amount
 * @property string $currency
 * @property ?string $status
 * @property ?string $reason
 * @property ?string $event_id
 * @property ?string $tenant_id
 */
class PaymentRefund extends Model
{
    use HasPaymentsConnection;

    protected $table = 'payment_refunds';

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
        ];
    }

    /**
     * The payment this refund was issued against.
     *
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }
}
