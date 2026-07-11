<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Gulf\Payments\Concerns\HasPaymentsConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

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
 * @property ?string $gateway_reference Nullable from v2: a row-first 'pending' row precedes the re_ stamp.
 * @property int $amount
 * @property string $currency
 * @property ?string $status
 * @property ?string $reason
 * @property ?string $event_id
 * @property ?string $tenant_id
 * @property ?string $idempotency_key v2: row-first uuid7 (tenant/acct-namespaced), UNIQUE.
 * @property ?string $charge_reference v2: the ch_ the refund was issued against.
 * @property ?string $failure_reason v2: gateway failure_reason on a failed refund.
 * @property ?Carbon $canceled_at v2: stamped when a requires_action refund is canceled.
 * @property ?string $application_fee_refund v2: the resulting fr_ id (1:1 attribute).
 * @property ?string $transfer_reversal v2: the resulting trr_/source_transfer_reversal id.
 * @property ?string $connected_account_id v2: acct_ the refund was created under (dormant until Connect ships).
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
            'canceled_at' => 'datetime',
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
