<?php

declare(strict_types=1);

namespace Gulf\Payments\Services;

use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Events\DisputeClosed;
use Gulf\Payments\Events\DisputeOpened;
use Gulf\Payments\Models\PaymentDispute;
use Gulf\Payments\Support\Redactor;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * WAVE 2 item D: chargeback lifecycle sync for the opt-in `payment_disputes`
 * table (module 'disputes'), driven from `charge.dispute.created/updated/closed`
 * webhooks.
 *
 * INVARIANT (WAVE2_BRIEF): this class NEVER touches a payment's status. That
 * remains exactly today's behavior — `charge.dispute.created` still flips the
 * payment to Disputed through the normal PaymentTransitioner path (this class
 * is called ADDITIONALLY for that event to open the detail row);
 * `charge.dispute.updated` / `charge.dispute.closed` are DISPUTE-ONLY —
 * WebhookController routes them here INSTEAD of the transitioner, so the
 * payment row is never touched for those two.
 *
 * Identity is (gateway, gateway_reference) — the gateway's own dispute id
 * (Stripe "dp_..."/case id) — so redelivery of the same event is idempotent.
 * A no-op (zero queries beyond the SchemaFeatures probe) when the 'disputes'
 * module flag is off or its table is absent.
 */
final class DisputeSync
{
    /**
     * Stripe's dispute.status vocabulary collapsed onto the ratified
     * needs_response|under_review|won|lost|warning_closed enum. `charge_refunded`
     * (merchant refunded to avoid/withdraw the dispute) is treated as a lost-
     * equivalent resolution since no distinct "withdrawn" state is ratified.
     */
    private const STATUS_MAP = [
        'warning_needs_response' => 'needs_response',
        'needs_response' => 'needs_response',
        'warning_under_review' => 'under_review',
        'under_review' => 'under_review',
        'won' => 'won',
        'lost' => 'lost',
        'charge_refunded' => 'lost',
        'warning_closed' => 'warning_closed',
    ];

    private const RESOLVED_STATUSES = ['won', 'lost', 'warning_closed'];

    /**
     * Per-instance memo of Schema::hasColumn() probes for the v2.1 additive
     * columns (reason, raw), so a disputes table without the v2.1 ALTER is never
     * written a column it lacks (R1 lesson).
     *
     * @var array<string, bool>
     */
    private array $columnExists = [];

    public function __construct(
        private readonly SchemaFeatures $schema,
        private readonly Dispatcher $events,
        private readonly Redactor $redactor,
    ) {}

    public function sync(string $gateway, PaymentRecord $payment, NormalizedEvent $event): void
    {
        if (! $this->schema->enabled('disputes')) {
            return;
        }

        $object = $event->raw['data']['object'] ?? null;

        if (! is_array($object)) {
            return;
        }

        $reference = $object['id'] ?? null;
        $amount = $object['amount'] ?? null;
        $currency = $object['currency'] ?? null;

        if (! is_string($reference) || $reference === '' || ! is_numeric($amount) || ! is_string($currency)) {
            return;
        }

        /** @var class-string<PaymentDispute> $class */
        $class = PaymentDispute::class;

        $status = self::STATUS_MAP[(string) ($object['status'] ?? '')] ?? 'needs_response';
        $resolvedNow = in_array($status, self::RESOLVED_STATUSES, true);
        $dueBy = $object['evidence_details']['due_by'] ?? null;

        $fill = function (PaymentDispute $row, bool $rowIsNew) use ($payment, $gateway, $reference, $amount, $currency, $status, $resolvedNow, $dueBy, $object, $event): void {
            $row->uuid = $row->uuid ?? (string) Str::orderedUuid();
            $row->payment_id = (int) $payment->id();
            $row->gateway = $gateway;
            $row->gateway_reference = $reference;
            $row->amount = (int) $amount;
            $row->currency = strtoupper($currency);
            $row->status = $status;

            if (is_numeric($dueBy)) {
                $row->evidence_due_at = Carbon::createFromTimestamp((int) $dueBy);
            }

            if ($rowIsNew) {
                $created = $object['created'] ?? null;
                $row->opened_at = is_numeric($created) ? Carbon::createFromTimestamp((int) $created) : Carbon::now();
            }

            if ($resolvedNow && $row->resolved_at === null) {
                $row->resolved_at = Carbon::now();
            }

            // v2.1 additive columns (guarded — they ship with the v2.1 disputes
            // ALTER). `reason` is the single most decision-relevant chargeback
            // field; `raw` is the lossless redacted backstop every other sync
            // table already carries.
            $reason = $object['reason'] ?? null;
            if (is_string($reason) && $reason !== '' && $this->hasColumn('reason')) {
                $row->setAttribute('reason', $reason);
            }

            if ($this->hasColumn('raw')) {
                $row->setAttribute('raw', $this->redactor->redact($object));
            }

            $row->event_id = $event->eventId;
            $row->tenant_id = $payment->tenantId();
        };

        $find = fn (): ?PaymentDispute => $class::query()
            ->where('gateway', $gateway)
            ->where('gateway_reference', $reference)
            ->first();

        $row = $find();
        $isNew = $row === null;
        $wasResolved = $row !== null && $row->resolved_at !== null;

        $row ??= new $class;
        $fill($row, $isNew);

        try {
            $row->save();
        } catch (UniqueConstraintViolationException) {
            // A concurrent DIFFERENT dispute event for the same (gateway,
            // gateway_reference) won the insert race. Re-fetch + update rather
            // than roll the whole webhook transaction back on the unique
            // violation; recompute wasResolved from the row that actually landed.
            $row = $find() ?? new $class;
            $isNew = false;
            $wasResolved = $row->resolved_at !== null;
            $fill($row, false);
            $row->save();
        }

        DB::afterCommit(function () use ($row, $isNew, $resolvedNow, $wasResolved): void {
            if ($isNew) {
                $this->events->dispatch(new DisputeOpened($row));
            }

            if ($resolvedNow && ! $wasResolved) {
                $this->events->dispatch(new DisputeClosed($row));
            }
        });
    }

    /**
     * Probe (and memoize) whether a column exists on the payment_disputes table,
     * so a partial / un-migrated table (one missing the v2.1 ALTER) is never
     * written a column it lacks (R1 lesson).
     */
    private function hasColumn(string $column): bool
    {
        if (array_key_exists($column, $this->columnExists)) {
            return $this->columnExists[$column];
        }

        $table = $this->schema->tableFor('disputes') ?? 'payment_disputes';

        return $this->columnExists[$column] = (new PaymentDispute)
            ->getConnection()
            ->getSchemaBuilder()
            ->hasColumn($table, $column);
    }
}
