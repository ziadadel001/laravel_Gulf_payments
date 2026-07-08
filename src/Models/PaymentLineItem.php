<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Gulf\Payments\Concerns\HasPaymentsConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Optional module model: payment_line_items (module 'line_items').
 *
 * Immutable charge-time snapshot of WHAT was paid for; business specifics live
 * in metadata json only. Rows are immutable after insert.
 *
 * @property int $id
 * @property string $uuid
 * @property int $payment_id
 * @property ?string $type
 * @property ?string $description
 * @property int $quantity
 * @property int $unit_amount
 * @property int $amount
 * @property ?int $tax_amount
 * @property string $currency
 * @property ?string $sellable_type
 * @property int|string|null $sellable_id
 * @property ?string $tenant_id
 * @property array<string, mixed>|null $metadata
 */
class PaymentLineItem extends Model
{
    use HasPaymentsConnection;

    protected $table = 'payment_line_items';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payment_id' => 'integer',
            'quantity' => 'integer',
            'unit_amount' => 'integer',
            'amount' => 'integer',
            'tax_amount' => 'integer',
            'metadata' => 'array',
        ];
    }

    /**
     * The payment this line item snapshots.
     *
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }

    /**
     * What the line refers to (product / plan / ...), when set.
     *
     * @return MorphTo<Model, $this>
     */
    public function sellable(): MorphTo
    {
        return $this->morphTo();
    }
}
