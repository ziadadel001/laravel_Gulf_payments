<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Gulf\Payments\Concerns\HasPaymentsConnection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Optional module model: payment_transfers (module 'transfers').
 *
 * v2.0.0 Wave 5 (Money movement, Edge 2c). Records one gateway transfer (Stripe
 * "tr_...") moving funds from the PLATFORM balance to a connected account — the
 * money-movement half of separate charges + transfers, and the anchor a
 * transfer reversal (trr_) reconciles against. Reads/writes only when the
 * transfers module is installed and its flag is on (Support\SchemaFeatures).
 * Services\TransferSync is the SOLE writer.
 *
 * R1 LESSON (Wave-2 BLOCKER-1 / Wave-3 precedent): this model deliberately
 * carries NO SoftDeletes trait and NO unconditional global read scope. A
 * transfer row is never soft-deleted; any partial-table filter is applied PER
 * QUERY behind a hasColumn guard, NEVER at boot, so a partial/un-migrated table
 * degrades to an unfiltered read rather than fataling every query in a
 * shared-process test runner.
 *
 * @property int $id
 * @property string $uuid
 * @property string $gateway
 * @property string $gateway_reference
 * @property ?string $connected_account_id
 * @property ?int $payment_id
 * @property int $amount
 * @property string $currency
 * @property int $amount_reversed
 * @property ?string $transfer_group
 * @property ?string $source_transaction
 * @property ?string $status
 * @property array<string, mixed>|null $raw
 * @property array<string, mixed>|null $metadata
 * @property ?string $tenant_id
 */
class PaymentTransfer extends Model
{
    use HasPaymentsConnection;

    protected $table = 'payment_transfers';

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
            'amount_reversed' => 'integer',
            'raw' => 'array',
            'metadata' => 'array',
        ];
    }

    /**
     * The platform payment this transfer's source_transaction (ch_) maps to,
     * when it could be resolved. Nullable — a transfer_group / independent
     * transfer need not map to any single payments.id.
     *
     * @return BelongsTo<Payment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }
}
