<?php

declare(strict_types=1);

use Gulf\Payments\Console\Commands\BackfillConnectedAccountsCommand;
use Gulf\Payments\Models\PaymentConnectedAccount;
use Gulf\Payments\Models\WebhookEvent;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/*
 * v2.0.0 Wave 3 — payments:backfill-connected-accounts. Retro-upserts
 * payment_connected_accounts rows from retained account.updated /
 * account.application.deauthorized payloads in payment_webhook_events, delegating
 * to the SOLE-writer ConnectedAccountSync. Mirrors payments:backfill-refunds.
 */

/**
 * @param  array<string, mixed>  $options
 * @return array{exitCode: int, output: string}
 */
function runBackfillConnectedAccountsCommand(array $options = []): array
{
    $command = new BackfillConnectedAccountsCommand;
    $command->setLaravel(app());

    $exitCode = $command->run(new ArrayInput($options), $output = new BufferedOutput);

    return ['exitCode' => $exitCode, 'output' => $output->fetch()];
}

function retainConnectWebhook(string $eventId, string $type, array $payload): void
{
    WebhookEvent::query()->create([
        'event_id' => $eventId,
        'gateway' => 'stripe',
        'type' => $type,
        'processed_at' => now(),
        'payload' => $payload,
    ]);
}

it('backfills PaymentConnectedAccount rows from retained account.updated payloads', function (): void {
    loadPaymentModule('connected_accounts');

    retainConnectWebhook('acct_bf1:evt_1', 'account.updated', [
        'id' => 'evt_1',
        'type' => 'account.updated',
        'account' => 'acct_bf1',
        'data' => ['object' => [
            'id' => 'acct_bf1', 'object' => 'account', 'type' => 'express',
            'charges_enabled' => true, 'payouts_enabled' => true, 'details_submitted' => true,
        ]],
    ]);

    $result = runBackfillConnectedAccountsCommand();

    expect($result['exitCode'])->toBe(0);

    $row = PaymentConnectedAccount::query()->where('gateway_reference', 'acct_bf1')->first();
    expect($row)->not->toBeNull()
        ->and((bool) $row->charges_enabled)->toBeTrue();
});

it('is idempotent — re-running does not duplicate rows', function (): void {
    loadPaymentModule('connected_accounts');

    retainConnectWebhook('acct_bf2:evt_1', 'account.updated', [
        'type' => 'account.updated',
        'account' => 'acct_bf2',
        'data' => ['object' => ['id' => 'acct_bf2', 'object' => 'account', 'charges_enabled' => false, 'payouts_enabled' => false]],
    ]);

    runBackfillConnectedAccountsCommand();
    runBackfillConnectedAccountsCommand();

    expect(PaymentConnectedAccount::query()->where('gateway_reference', 'acct_bf2')->count())->toBe(1);
});

it('resolves the acct_ from the top-level account for a retained deauthorized payload', function (): void {
    loadPaymentModule('connected_accounts');

    // Seed a live row, then a retained deauthorized event whose data.object is the
    // Application (ca_), so the acct_ must come from the top-level 'account'.
    retainConnectWebhook('acct_bf3:evt_1', 'account.updated', [
        'type' => 'account.updated',
        'account' => 'acct_bf3',
        'data' => ['object' => ['id' => 'acct_bf3', 'object' => 'account', 'charges_enabled' => true, 'payouts_enabled' => true]],
    ]);
    retainConnectWebhook('acct_bf3:evt_2', 'account.application.deauthorized', [
        'type' => 'account.application.deauthorized',
        'account' => 'acct_bf3',
        'data' => ['object' => ['id' => 'ca_app', 'object' => 'application']],
    ]);

    runBackfillConnectedAccountsCommand();

    $row = PaymentConnectedAccount::query()->where('gateway_reference', 'acct_bf3')->first();
    expect($row)->not->toBeNull()
        ->and($row->deauthorized_at)->not->toBeNull();
});

it('a --dry-run reports without persisting', function (): void {
    loadPaymentModule('connected_accounts');

    retainConnectWebhook('acct_bf4:evt_1', 'account.updated', [
        'type' => 'account.updated',
        'account' => 'acct_bf4',
        'data' => ['object' => ['id' => 'acct_bf4', 'object' => 'account']],
    ]);

    $result = runBackfillConnectedAccountsCommand(['--dry-run' => true]);

    expect($result['exitCode'])->toBe(0)
        ->and($result['output'])->toContain('dry-run')
        ->and(PaymentConnectedAccount::query()->count())->toBe(0);
});

it('FAILS with a clear message when the connected_accounts module is off', function (): void {
    $result = runBackfillConnectedAccountsCommand();

    expect($result['exitCode'])->toBe(1)
        ->and($result['output'])->toContain('connected_accounts');
});
