<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\PaymentProcessing;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Gateways\Tamara\TamaraConfig;
use Gulf\Payments\Gateways\Tamara\TamaraErrorMapper;
use Gulf\Payments\Gateways\Tamara\TamaraGateway;
use Gulf\Payments\Gateways\Tamara\TamaraStatusMapper;
use Gulf\Payments\Gateways\Tamara\TamaraWebhookParser;
use Gulf\Payments\Jobs\ReconcilePendingPayments;
use Gulf\Payments\Models\Payment;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

/**
 * v2.5.0 (Tamara) — the RECONCILE safety net, entirely EMERGENT (design §9):
 * ReconcilePendingPayments is UNTOUCHED. Its existing STUCK scan +
 * unconditional same-state applyEvent gives Tamara, for free:
 *   1. a stuck-`approved` (Processing) row → retrieve `approved` → same-state re-apply
 *      RE-EMITS PaymentProcessing (the surface the queued authorise reactor rides);
 *   2. retrieve `authorised` → RequiresCapture, retrieve `expired` → Expired (proving the
 *      ONE new processing→expired state-machine edge end-to-end);
 *   3. a stuck `Created` checkout → retrieve `declined` → Failed / `expired` → Expired
 *      (the PRIMARY decline/expire mechanism — order_declined/order_expired webhooks are
 *      unconfirmed).
 */
const TM_RECON_NOTIFICATION_TOKEN = 'tamara_reconcile_notification_token_000001';

beforeEach(function (): void {
    $config = TamaraConfig::fromArray([
        'api_token' => 'tamara_api_reconcile',
        'notification_token' => TM_RECON_NOTIFICATION_TOKEN,
        'base_url' => 'https://api-sandbox.tamara.co',
    ]);
    $status = new TamaraStatusMapper;

    $driver = new TamaraGateway($config, $status, new TamaraErrorMapper, new TamaraWebhookParser($config, $status));

    config()->set('payments.gateways.tamara', ['driver' => TamaraGateway::class, 'auto_authorise' => true]);

    Payments::extend('tamara', fn () => $driver);
});

/**
 * A retrieved Tamara order at a given status (GET /orders/{id}).
 *
 * @return array<string, mixed>
 */
function tmReconOrder(string $status, string $ref): array
{
    return [
        'order_id' => $ref,
        'status' => $status,
        'total_amount' => ['amount' => '300.00', 'currency' => 'SAR'],
        'updated_at' => '2026-01-01T00:00:00Z',
        'created_at' => '2026-01-01T00:00:00Z',
    ];
}

/** A persisted, STUCK tamara row backdated past the reuse window so reconcile scans it. */
function tamaraStuckRow(PaymentStatus $status, string $ref): Payment
{
    $row = Payment::factory()->create([
        'flow' => 'hosted_checkout',
        'gateway' => 'tamara',
        'strategy' => 'hosted_checkout',
        'gateway_reference' => $ref,
        'status' => $status,
        'currency' => 'SAR',
        'amount_authorized' => 30000,
        'amount_captured' => 0,
        'amount_refunded' => 0,
    ]);

    // Backdate updated_at past the default 86400s reuse window (direct write bypasses
    // Eloquent timestamps) so the STUCK scan's `updated_at <= threshold` selects it.
    DB::table('payments')->where('id', $row->id())->update(['updated_at' => Carbon::now()->subDays(2)]);

    return $row;
}

function runTamaraReconcile(): void
{
    app()->call([new ReconcilePendingPayments, 'handle']);
}

it('re-emits PaymentProcessing for a stuck approved order (the authorise re-trigger surface)', function (): void {
    $row = tamaraStuckRow(PaymentStatus::Processing, 'ord_stuck_approved');

    Http::fake(['*/orders/*' => Http::response(tmReconOrder('approved', 'ord_stuck_approved'), 200)]);

    $processing = 0;
    Event::listen(PaymentProcessing::class, function () use (&$processing): void {
        $processing++;
    });

    runTamaraReconcile();

    $row->refresh();
    // Same-state stay (approved → Processing), and the re-apply RE-EMITTED PaymentProcessing —
    // exactly the event the queued reactor keys off to re-fire authorizeOrder().
    expect($row->status())->toBe(PaymentStatus::Processing)
        ->and($processing)->toBeGreaterThanOrEqual(1);
});

it('advances a stuck Processing order to RequiresCapture on a retrieved authorised status', function (): void {
    $row = tamaraStuckRow(PaymentStatus::Processing, 'ord_stuck_auth');

    Http::fake(['*/orders/*' => Http::response(tmReconOrder('authorised', 'ord_stuck_auth'), 200)]);

    runTamaraReconcile();

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::RequiresCapture);
});

it('expires a stuck Processing order via the ONE new processing→expired edge', function (): void {
    $row = tamaraStuckRow(PaymentStatus::Processing, 'ord_stuck_exp');

    Http::fake(['*/orders/*' => Http::response(tmReconOrder('expired', 'ord_stuck_exp'), 200)]);

    runTamaraReconcile();

    $row->refresh();
    // Without the v2.5.0 state-machine edit this transition would be dropped as illegal and
    // the row would wedge at Processing forever — this proves the edge end-to-end.
    expect($row->status())->toBe(PaymentStatus::Expired);
});

it('fails a stuck Created checkout on a retrieved declined status', function (): void {
    $row = tamaraStuckRow(PaymentStatus::Created, 'ord_created_declined');

    Http::fake(['*/orders/*' => Http::response(tmReconOrder('declined', 'ord_created_declined'), 200)]);

    runTamaraReconcile();

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Failed);
});

it('expires a stuck Created checkout on a retrieved expired status', function (): void {
    $row = tamaraStuckRow(PaymentStatus::Created, 'ord_created_expired');

    Http::fake(['*/orders/*' => Http::response(tmReconOrder('expired', 'ord_created_expired'), 200)]);

    runTamaraReconcile();

    $row->refresh();
    expect($row->status())->toBe(PaymentStatus::Expired);
});
