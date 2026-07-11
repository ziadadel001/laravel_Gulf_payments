<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Gulf\Payments\Concerns\HasPaymentsConnection;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * Optional module model: payment_connected_accounts (module 'connected_accounts').
 *
 * v2.0.0 Wave 3 (Connect ACCOUNTS + ingress). Maps a local owner (a seller/
 * vendor) to its per-gateway Stripe Connect "acct_..." identity and mirrors the
 * onboarding capability state the account.* connect webhooks report. Reads/writes
 * only when the connected_accounts module is installed and its flag is on (see
 * Support\SchemaFeatures). ConnectedAccountSync is the SOLE writer.
 *
 * R1 LESSON (Wave-2 BLOCKER-1): this model deliberately carries NO SoftDeletes
 * trait and NO unconditional global read scope. deauthorized_at is a PLAIN
 * nullable timestamp; a "hide deauthorized" filter is applied PER QUERY behind a
 * hasColumn guard (scopeActive) — NEVER at boot time — so a partial/un-migrated
 * table (one lacking deauthorized_at) degrades to an unfiltered read rather than
 * fataling every query in a shared-process test runner. isDeauthorized() likewise
 * probes the column per call before reading it.
 *
 * @property int $id
 * @property string $uuid
 * @property string $gateway
 * @property string $gateway_reference
 * @property ?string $tenant_id
 * @property ?string $owner_type
 * @property int|string|null $owner_id
 * @property ?string $type
 * @property bool $charges_enabled
 * @property bool $payouts_enabled
 * @property bool $details_submitted
 * @property ?string $disabled_reason
 * @property array<string, mixed>|null $requirements
 * @property array<string, mixed>|null $raw
 * @property array<string, mixed>|null $metadata
 * @property Carbon|null $deauthorized_at
 */
class PaymentConnectedAccount extends Model
{
    use HasPaymentsConnection;

    protected $table = 'payment_connected_accounts';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'charges_enabled' => 'boolean',
            'payouts_enabled' => 'boolean',
            'details_submitted' => 'boolean',
            'requirements' => 'array',
            'raw' => 'array',
            'metadata' => 'array',
            'deauthorized_at' => 'datetime',
        ];
    }

    /**
     * The local owner (seller/vendor: User/Team/...) this connected account
     * belongs to.
     *
     * @return MorphTo<Model, $this>
     */
    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Whether this account has been deauthorized (the platform's OAuth access was
     * revoked). PER-CALL hasColumn-guarded: on a partial table lacking the column
     * this reads false rather than raising a missing-column error (R1 lesson).
     */
    public function isDeauthorized(): bool
    {
        if (! $this->deauthorizedColumnExists()) {
            return false;
        }

        return $this->deauthorized_at !== null;
    }

    /**
     * Restrict a query to accounts that have NOT been deauthorized. The
     * whereNull('deauthorized_at') filter is applied PER QUERY only when the
     * column actually exists — an un-migrated/partial table degrades to an
     * unfiltered (byte-identical) read instead of fataling. The probe is NEVER
     * memoized at boot so a shared-process runner sees both table shapes.
     *
     * @param  Builder<PaymentConnectedAccount>  $query
     * @return Builder<PaymentConnectedAccount>
     */
    public function scopeActive(Builder $query): Builder
    {
        if ($this->deauthorizedColumnExists()) {
            $query->whereNull('deauthorized_at');
        }

        return $query;
    }

    /**
     * Fresh per-call probe of the deauthorized_at column on this model's
     * connection. Intentionally NOT memoized (see the class docblock / the
     * Wave-2 ColumnGuardedSoftDeletingScope note).
     */
    private function deauthorizedColumnExists(): bool
    {
        return $this->getConnection()
            ->getSchemaBuilder()
            ->hasColumn($this->getTable(), 'deauthorized_at');
    }
}
