<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Gulf\Payments\Concerns\HasPaymentsConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Optional module model: payment_fees (module 'fees').
 *
 * Processing/application/dispute fee rows against a payment or a payout,
 * harvested from balance-transaction data already in raw payloads — makes net
 * revenue computable.
 *
 * @property int $id
 * @property ?string $feeable_type
 * @property int|string|null $feeable_id
 * @property ?int $payout_id
 * @property string $gateway
 * @property ?string $gateway_reference
 * @property ?string $fee_type
 * @property int $amount
 * @property string $currency
 * @property ?string $tenant_id
 * @property array<string, mixed>|null $raw
 */
class PaymentFee extends Model
{
    use HasPaymentsConnection;

    protected $table = 'payment_fees';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payout_id' => 'integer',
            'amount' => 'integer',
            'raw' => 'array',
        ];
    }

    /**
     * The payment or payout this fee is charged against.
     *
     * @return MorphTo<Model, $this>
     */
    public function feeable(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The payout this fee was deducted from, when set.
     *
     * @return BelongsTo<PaymentPayout, $this>
     */
    public function payout(): BelongsTo
    {
        return $this->belongsTo(PaymentPayout::class, 'payout_id');
    }
}
