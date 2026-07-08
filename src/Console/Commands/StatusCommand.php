<?php

declare(strict_types=1);

namespace Gulf\Payments\Console\Commands;

use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Contracts\PaymentRepository;
use Gulf\Payments\Models\Payment;
use Illuminate\Console\Command;

/**
 * `php artisan payments:status {uuid}` (WAVE3_BRIEF item F) — a read-only
 * record inspector. Turns tinker-spelunking a stuck row (especially
 * deposit_balance's opaque parent/child failure model) into one command.
 * Zero new persistence: everything below reads through the existing
 * PaymentRepository seam (+ a couple of plain Eloquent lookups for
 * parent/children, guarded so a non-Eloquent repository swap never fatals).
 */
final class StatusCommand extends Command
{
    /** @var string */
    protected $signature = 'payments:status
        {uuid : The payment\'s public UUID}
        {--json : Output a machine-readable JSON report}';

    /** @var string */
    protected $description = 'Render a payment record: status, ledger, and parent/child linkage.';

    public function handle(PaymentRepository $repository): int
    {
        $uuidArgument = $this->argument('uuid');
        $uuid = is_string($uuidArgument) ? $uuidArgument : '';
        $record = $repository->findByUuid($uuid);

        if ($record === null) {
            $this->components->error("No payment found for uuid [{$uuid}].");

            return self::FAILURE;
        }

        $report = $this->buildReport($record);

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->renderHuman($report);

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildReport(PaymentRecord $record): array
    {
        return [
            'uuid' => $record->uuid(),
            'flow' => $record->flow(),
            'gateway' => $record->gateway(),
            'strategy' => $record->strategy(),
            'status' => $record->status()->value,
            'gateway_reference' => $record->gatewayReference(),
            'idempotency_key' => $record->idempotencyKey(),
            'tenant_id' => $record->tenantId(),
            'currency' => $record->currency(),
            'ledger' => [
                'authorized' => $record->amountAuthorized()->minorUnits(),
                'captured' => $record->amountCaptured()->minorUnits(),
                'refunded' => $record->amountRefunded()->minorUnits(),
            ],
            'expires_at' => $record->expiresAt()?->format(\DateTimeInterface::ATOM),
            'balance_due' => $record->balanceDue()?->minorUnits(),
            'balance_due_at' => $record->balanceDueAt()?->format(\DateTimeInterface::ATOM),
            'saved_payment_method' => $record->savedPaymentMethod(),
            'customer_reference' => $record->customerReference(),
            'last_event_at' => $record->lastEventAt()?->format(\DateTimeInterface::ATOM),
            'parent' => $this->parentSummary($record),
            'failed_children' => $this->failedChildrenSummary($record),
            'metadata' => $record->metadata(),
        ];
    }

    /**
     * @return array{uuid: string, status: string}|null
     */
    private function parentSummary(PaymentRecord $record): ?array
    {
        $parentId = $record->parentId();

        if ($parentId === null || ! class_exists(Payment::class)) {
            return null;
        }

        /** @var Payment|null $parent */
        $parent = Payment::query()->find($parentId);

        if ($parent === null) {
            return null;
        }

        return ['uuid' => $parent->uuid(), 'status' => $parent->status()->value];
    }

    /**
     * @return list<array{uuid: string, status: string}>
     */
    private function failedChildrenSummary(PaymentRecord $record): array
    {
        $id = $record->id();

        if ($id === null) {
            return [];
        }

        return array_values(Payment::query()
            ->failedChildrenOf($id)
            ->get()
            ->map(static fn (Payment $child): array => ['uuid' => $child->uuid(), 'status' => $child->status()->value])
            ->all());
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function renderHuman(array $report): void
    {
        $this->components->twoColumnDetail('UUID', $report['uuid']);
        $this->components->twoColumnDetail('Flow / Gateway / Strategy', "{$report['flow']} / {$report['gateway']} / {$report['strategy']}");
        $this->components->twoColumnDetail('Status', $report['status']);
        $this->components->twoColumnDetail('Gateway reference', $report['gateway_reference'] ?? '-');
        $this->components->twoColumnDetail('Idempotency key', $report['idempotency_key'] ?? '-');
        $this->components->twoColumnDetail('Tenant', $report['tenant_id'] ?? '-');

        $ledger = $report['ledger'];
        $this->components->twoColumnDetail(
            'Ledger ('.$report['currency'].')',
            "authorized={$ledger['authorized']} captured={$ledger['captured']} refunded={$ledger['refunded']}",
        );

        if ($report['expires_at'] !== null) {
            $this->components->twoColumnDetail('Expires at', $report['expires_at']);
        }

        if ($report['balance_due'] !== null) {
            $this->components->twoColumnDetail('Balance due', "{$report['balance_due']} (due at {$report['balance_due_at']})");
        }

        if ($report['saved_payment_method'] !== null) {
            $this->components->twoColumnDetail('Saved payment method', $report['saved_payment_method']);
        }

        if ($report['parent'] !== null) {
            $this->components->twoColumnDetail('Parent', "{$report['parent']['uuid']} ({$report['parent']['status']})");
        }

        if ($report['failed_children'] !== []) {
            foreach ($report['failed_children'] as $child) {
                $this->components->twoColumnDetail('Failed child', "{$child['uuid']} ({$child['status']})");
            }
        }

        if ($report['metadata'] !== []) {
            $this->line('  <fg=gray>metadata</> '.json_encode($report['metadata'], JSON_UNESCAPED_SLASHES));
        }
    }
}
