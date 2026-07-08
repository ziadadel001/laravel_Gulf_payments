<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Gulf\Payments\Concerns\HasPaymentsConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Optional module model: payment_payouts (module 'payouts').
 *
 * Gateway settlements to the merchant/connected account (Stripe po_, PayPal
 * batch), fed from payout webhooks. Does not reference any payment row.
 *
 * @property int $id
 * @property string $uuid
 * @property string $gateway
 * @property string $gateway_reference
 * @property int $amount
 * @property string $currency
 * @property ?string $status
 * @property ?Carbon $arrival_date
 * @property ?string $destination
 * @property ?string $tenant_id
 * @property array<string, mixed>|null $raw
 */
class PaymentPayout extends Model
{
    use HasPaymentsConnection;

    protected $table = 'payment_payouts';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount' => 'integer',
            'arrival_date' => 'date',
            'raw' => 'array',
        ];
    }

    /**
     * The fee rows harvested against this payout (fees module).
     *
     * @return HasMany<PaymentFee, $this>
     */
    public function fees(): HasMany
    {
        return $this->hasMany(PaymentFee::class, 'payout_id');
    }
}
