<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Gulf\Payments\Concerns\HasPaymentsConnection;
use Gulf\Payments\Support\ColumnGuardedSoftDeletingScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * Optional module model: payment_customers (module 'customers').
 *
 * Maps a local owner model to a per-gateway/per-tenant customer identity
 * (Stripe cus_, PayPal payer_id). Reads/writes only when the customers module
 * is installed and its flag is on (see Support\SchemaFeatures).
 *
 * The v2 Wave-2 management columns (name/phone/default_payment_method/deleted_at)
 * are added by the additive add_customer_management_columns migration; a v1
 * customers table without that ALTER simply never has them written (CustomerSync
 * hasColumn-guards every write).
 *
 * SOFT DELETES (Fable BLOCKER-1): SoftDeletes' unconditional whereNull(
 * 'deleted_at') read scope would FATAL every read on a v1 customers table that
 * lacks the deleted_at column. bootSoftDeletes() is overridden below to register
 * the COLUMN-GUARDED scope instead, which decides the whereNull filter PER QUERY
 * (never at boot): a migrated table hides trashed rows, an un-ALTERed table
 * degrades to an unfiltered (byte-identical v1) read rather than fataling.
 * CustomerSync likewise hasColumn-guards its soft-delete WRITE (delete()).
 *
 * @property int $id
 * @property string $uuid
 * @property string $gateway
 * @property string $gateway_reference
 * @property ?string $tenant_id
 * @property ?string $owner_type
 * @property int|string|null $owner_id
 * @property ?string $email
 * @property ?string $name
 * @property ?string $phone
 * @property ?string $default_payment_method
 * @property array<string, mixed>|null $raw
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $deleted_at
 */
class PaymentCustomer extends Model
{
    use HasPaymentsConnection;
    use SoftDeletes;

    protected $table = 'payment_customers';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * Register the COLUMN-GUARDED soft-delete scope in place of the default
     * SoftDeletingScope (Fable BLOCKER-1). This overrides the SoftDeletes trait's
     * boot hook so the whereNull('deleted_at') read filter is applied per query
     * only when the column exists — a customers table without the Wave-2 ALTER
     * degrades (no filter, no fatal) instead of turning every read fatal. The
     * decision is NEVER memoized at boot, so it survives a shared-process runner
     * where a v1-shape table and a migrated table both appear in one run.
     */
    public static function bootSoftDeletes(): void
    {
        static::addGlobalScope(new ColumnGuardedSoftDeletingScope);
    }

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
