<?php

declare(strict_types=1);

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Gateways\MyFatoorah\MyFatoorahStatusMapper;

beforeEach(function (): void {
    $this->mapper = new MyFatoorahStatusMapper;
});

it('maps the create envelope to Created', function (): void {
    expect($this->mapper->fromCreate())->toBe(PaymentStatus::Created);
});

/**
 * Table A — the WEBHOOK vocab. Columns: invoiceStatus, transactionStatus →
 * expected PaymentStatus (transaction precedence over the invoice rollup).
 */
dataset('webhook_statuses', [
    'txn SUCCESS → succeeded' => ['PAID', 'SUCCESS', PaymentStatus::Succeeded],
    'txn FAILED → failed' => ['PENDING', 'FAILED', PaymentStatus::Failed],
    'txn CANCELED → canceled' => ['PENDING', 'CANCELED', PaymentStatus::Canceled],
    'no txn, invoice PAID → succeeded' => ['PAID', null, PaymentStatus::Succeeded],
    'no txn, invoice PENDING → processing' => ['PENDING', null, PaymentStatus::Processing],
    'empty-string txn falls through to invoice rollup' => ['PAID', '', PaymentStatus::Succeeded],
]);

it('maps every documented webhook status', function (?string $invoice, ?string $txn, PaymentStatus $expected): void {
    expect($this->mapper->fromWebhook($invoice, $txn))->toBe($expected);
})->with('webhook_statuses');

it('throws on the webhook AUTHORIZE transaction status (disclaimed holds)', function (): void {
    $this->mapper->fromWebhook('PENDING', 'AUTHORIZE');
})->throws(UnmappedGatewayStatus::class);

it('carries the native webhook status in the AUTHORIZE unmapped context', function (): void {
    try {
        $this->mapper->fromWebhook('PENDING', 'AUTHORIZE', ['gateway_reference' => '6409988']);
        $this->fail('expected UnmappedGatewayStatus');
    } catch (UnmappedGatewayStatus $e) {
        expect($e->context())->toMatchArray(['gateway' => 'myfatoorah', 'gateway_reference' => '6409988'])
            ->and($e->context()['native_status'])->toContain('AUTHORIZE');
    }
});

it('throws on an unknown webhook transaction status', function (): void {
    $this->mapper->fromWebhook('PENDING', 'TOTALLY_BOGUS');
})->throws(UnmappedGatewayStatus::class);

it('throws on an unknown webhook invoice status with no transaction', function (): void {
    $this->mapper->fromWebhook('WEIRD', null);
})->throws(UnmappedGatewayStatus::class);

/**
 * Table B — the REST GetPaymentStatus vocab. Columns: invoiceStatus,
 * transactionStatus → expected PaymentStatus.
 */
dataset('inquiry_statuses', [
    'Paid → succeeded' => ['Paid', null, PaymentStatus::Succeeded],
    'Expired → expired' => ['Expired', null, PaymentStatus::Expired],
    'Canceled → canceled' => ['Canceled', null, PaymentStatus::Canceled],
    'Pending + Succss (docs misspelling) → succeeded' => ['Pending', 'Succss', PaymentStatus::Succeeded],
    'Pending + Success (correct spelling) → succeeded' => ['Pending', 'Success', PaymentStatus::Succeeded],
    'Pending + Failed → failed' => ['Pending', 'Failed', PaymentStatus::Failed],
    'Pending + InProgress → processing' => ['Pending', 'InProgress', PaymentStatus::Processing],
    'Pending + no matched attempt → processing' => ['Pending', null, PaymentStatus::Processing],
]);

it('maps every documented inquiry status', function (string $invoice, ?string $txn, PaymentStatus $expected): void {
    expect($this->mapper->fromInquiry($invoice, $txn))->toBe($expected);
})->with('inquiry_statuses');

it('throws on an unknown inquiry invoice status', function (): void {
    $this->mapper->fromInquiry('Teleported');
})->throws(UnmappedGatewayStatus::class);

it('throws on an unknown pending-attempt inquiry status', function (): void {
    $this->mapper->fromInquiry('Pending', 'Quantum');
})->throws(UnmappedGatewayStatus::class);
