<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Gulf\Payments\Concerns\HasPaymentsConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Optional module model: payment_methods (module 'vault').
 *
 * A tokenized vault entry (card/wallet) belonging to a PaymentCustomer, upserted
 * opportunistically from the existing recordSavedPaymentMethod path.
 *
 * @property int $id
 * @property string $uuid
 * @property ?int $payment_customer_id
 * @property string $gateway
 * @property string $gateway_reference
 * @property ?string $tenant_id
 * @property ?string $type
 * @property ?string $brand
 * @property ?string $last4
 * @property ?int $exp_month
 * @property ?int $exp_year
 * @property ?string $fingerprint
 * @property bool $is_default
 * @property array<string, mixed>|null $raw
 */
class PaymentMethod extends Model
{
    use HasPaymentsConnection;

    protected $table = 'payment_methods';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payment_customer_id' => 'integer',
            'exp_month' => 'integer',
            'exp_year' => 'integer',
            'is_default' => 'boolean',
            'raw' => 'array',
        ];
    }

    /**
     * The customer this payment method is vaulted against.
     *
     * @return BelongsTo<PaymentCustomer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(PaymentCustomer::class, 'payment_customer_id');
    }
}
