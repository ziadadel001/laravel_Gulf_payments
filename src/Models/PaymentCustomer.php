<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Gulf\Payments\Concerns\HasPaymentsConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Optional module model: payment_customers (module 'customers').
 *
 * Maps a local owner model to a per-gateway/per-tenant customer identity
 * (Stripe cus_, PayPal payer_id). Reads/writes only when the customers module
 * is installed and its flag is on (see Support\SchemaFeatures).
 *
 * @property int $id
 * @property string $uuid
 * @property string $gateway
 * @property string $gateway_reference
 * @property ?string $tenant_id
 * @property ?string $owner_type
 * @property int|string|null $owner_id
 * @property ?string $email
 * @property array<string, mixed>|null $raw
 * @property array<string, mixed>|null $metadata
 */
class PaymentCustomer extends Model
{
    use HasPaymentsConnection;

    protected $table = 'payment_customers';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'raw' => 'array',
            'metadata' => 'array',
        ];
    }

    /**
     * The local owner (User / Team / ...) this gateway customer belongs to.
     *
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * The vault entries (cards/wallets) tokenized against this customer.
     *
     * @return HasMany<PaymentMethod, $this>
     */
    public function paymentMethods(): HasMany
    {
        return $this->hasMany(PaymentMethod::class, 'payment_customer_id');
    }
}
