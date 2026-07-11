<?php

declare(strict_types=1);

use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\RefundDetail;
use Gulf\Payments\Data\RefundRequest;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Enums\RefundReason;
use Gulf\Payments\Enums\RefundStatus;
use Gulf\Payments\Events\RefundCanceled;
use Gulf\Payments\Events\RefundCreated;
use Gulf\Payments\Events\RefundFailed;
use Gulf\Payments\Events\RefundSucceeded;
use Gulf\Payments\Exceptions\RefundException;
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Flows\PaymentIntentFlow;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Models\PaymentRefund;
use Gulf\Payments\Services\RefundSync;
use Gulf\Payments\Support\SchemaFeatures;

use function Gulf\Payments\Tests\Support\loadPaymentModule;

use Gulf\Payments\Tests\Support\ProgrammableDriver;
use Gulf\Payments\Tests\Support\RefundManagementDriver;
use Illuminate\Support\Str;

/**
 * v2.0.0 Wave 1 — the Payments::refunds() DX + persistence surface (OPUS-B).
 *
 * Exercises the enriched Contracts\SupportsRefundManagement path via a
 * network-free RefundManagementDriver: row-first uuid7 idempotency, ledger
 * accounting, reasons, the tightened cancel precondition + reversal recompute,
 * local-vs-gateway list, and degrade-to-primitive.
 */
beforeEach(function (): void {
    $this->driver = new RefundManagementDriver;

    config()->set('payments.gateways.refmgmt', ['driver' => RefundManagementDriver::class]);
    config()->set('payments.flows.pay_now.gateway', 'refmgmt');
    config()->set('payments.flows.pay_now.strategy', 'payment_intent');

    $driver = $this->driver;
    Payments::extend('refmgmt', fn () => $driver);

    $this->app->make(GatewayManager::class)
        ->registerFlow(PaymentIntentFlow::name(), PaymentIntentFlow::class);
});

/** Charge $amount on pay_now and return the payment uuid. */
function refundCharge(string $amount = '40.00', string $currency = 'USD', ?string $key = null): string
{
    $pending = Payments::flow('pay_now')
        ->charge(Money::of($amount, $currency))
        ->idempotencyKey($key ?? ('chg-'.uniqid()))
        ->execute();

    return $pending->payment()->uuid();
}

// --- full / partial / multiple-partial ledger accounting --------------------

it('full refund moves the ledger to Refunded, writes one row, and fires RefundCreated + RefundSucceeded', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');

    $created = null;
    $succeeded = null;
    $this->app->make('events')->listen(RefundCreated::class, function ($e) use (&$created): void {
        $created = $e->refund;
    });
    $this->app->make('events')->listen(RefundSucceeded::class, function ($e) use (&$succeeded): void {
        $succeeded = $e->refund;
    });

    $this->driver->program('createRefund', new RefundDetail(
        refundReference: 're_full_1',
        gatewayReference: 'pi_full',
        chargeReference: null,
        amount: Money::of('40.00', 'USD'),
        status: RefundStatus::Succeeded,
        reason: null,
        failureReason: null,
        applicationFeeRefund: null,
        transferReversal: null,
        connectedAccountId: null,
    ));

    $pending = Payments::refunds()->of($uuid)->fullAmount()->execute();

    expect($pending->status())->toBe(PaymentStatus::Refunded);

    $payment = Payment::query()->where('uuid', $uuid)->first();
    expect($payment->amountRefunded()->minorUnits())->toBe(4000);

    $rows = PaymentRefund::query()->where('payment_id', $payment->id())->get();
    expect($rows)->toHaveCount(1)
        ->and($rows[0]->gateway_reference)->toBe('re_full_1')
        ->and($rows[0]->status)->toBe('succeeded')
        ->and($rows[0]->amount)->toBe(4000)
        ->and($rows[0]->idempotency_key)->not->toBeNull()
        ->and($created)->not->toBeNull()
        ->and($succeeded)->not->toBeNull()
        ->and($succeeded->is($rows[0]))->toBeTrue();
});

it('partial refund resolves PartiallyRefunded and persists the reason', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');

    $pending = Payments::refunds()->of($uuid)
        ->amount(Money::of('15.00', 'USD'))
        ->reason(RefundReason::RequestedByCustomer)
        ->execute();

    expect($pending->status())->toBe(PaymentStatus::PartiallyRefunded);

    $payment = Payment::query()->where('uuid', $uuid)->first();
    expect($payment->amountRefunded()->minorUnits())->toBe(1500);

    $row = PaymentRefund::query()->where('payment_id', $payment->id())->first();
    expect($row->amount)->toBe(1500)
        ->and($row->reason)->toBe('requested_by_customer')
        ->and($row->status)->toBe('succeeded');
});

it('multiple partial refunds accumulate on the ledger across distinct rows', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');

    Payments::refunds()->of($uuid)->amount(Money::of('15.00', 'USD'))->execute();
    $second = Payments::refunds()->of($uuid)->amount(Money::of('25.00', 'USD'))->execute();

    // 15 + 25 == 40 captured → the ledger resolves to a full Refunded.
    expect($second->status())->toBe(PaymentStatus::Refunded);

    $payment = Payment::query()->where('uuid', $uuid)->first();
    expect($payment->amountRefunded()->minorUnits())->toBe(4000)
        ->and(PaymentRefund::query()->where('payment_id', $payment->id())->count())->toBe(2);
});

// --- row-first idempotency: retry vs a genuine second refund ----------------

it('a retry with the same idempotency key reuses the row and does not re-charge the ledger', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');

    Payments::refunds()->of($uuid)->amount(Money::of('20.00', 'USD'))->idempotencyKey('retry-1')->execute();
    $retry = Payments::refunds()->of($uuid)->amount(Money::of('20.00', 'USD'))->idempotencyKey('retry-1')->execute();

    $payment = Payment::query()->where('uuid', $uuid)->first();

    expect($payment->amountRefunded()->minorUnits())->toBe(2000)
        ->and($retry->status())->toBe(PaymentStatus::PartiallyRefunded)
        ->and(PaymentRefund::query()->where('payment_id', $payment->id())->count())->toBe(1)
        // The gateway was hit exactly once — the retry short-circuited on the row.
        ->and($this->driver->callCount('createRefund'))->toBe(1);
});

it('a second intended refund mints a new key and a new row (the same-amount limitation is gone)', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');

    // Two intended partial refunds of the SAME amount, no explicit key each time.
    Payments::refunds()->of($uuid)->amount(Money::of('10.00', 'USD'))->execute();
    Payments::refunds()->of($uuid)->amount(Money::of('10.00', 'USD'))->execute();

    $payment = Payment::query()->where('uuid', $uuid)->first();

    expect($payment->amountRefunded()->minorUnits())->toBe(2000)
        ->and(PaymentRefund::query()->where('payment_id', $payment->id())->count())->toBe(2)
        ->and($this->driver->callCount('createRefund'))->toBe(2);

    // The two rows carry DISTINCT idempotency keys and re_ ids.
    $rows = PaymentRefund::query()->where('payment_id', $payment->id())->get();
    expect($rows[0]->idempotency_key)->not->toBe($rows[1]->idempotency_key)
        ->and($rows[0]->gateway_reference)->not->toBe($rows[1]->gateway_reference);
});

// --- MF-3: forward-ledger replay guard keyed off idempotency_key -------------

it('MF-3: a replayed refund after a crash before the re_ stamp does not double-count the ledger', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');

    // First attempt: createRefund applied + ledger moved + row stamped.
    Payments::refunds()->of($uuid)->amount(Money::of('20.00', 'USD'))->idempotencyKey('mf3')->execute();

    $payment = Payment::query()->where('uuid', $uuid)->first();
    expect($payment->amountRefunded()->minorUnits())->toBe(2000);

    // Simulate a crash BETWEEN createRefund (Stripe applied + ledger moved) and
    // stampRow (the re_ write): the row-first row is left pending with a NULL
    // gateway_reference — exactly the state the OLD gateway_reference-keyed
    // pre-check failed to recognize as an already-completed attempt (so it re-ran
    // applyForwardLedger → double-count).
    $row = PaymentRefund::query()->where('payment_id', $payment->id())->first();
    $row->gateway_reference = null;
    $row->status = RefundStatus::Pending->value;
    $row->save();

    $callsBefore = $this->driver->callCount('createRefund');

    // Retry with the SAME key: the MF-3 pre-check keys off the persisted
    // idempotency_key (not gateway_reference), so it short-circuits BEFORE
    // re-hitting the gateway or re-moving the ledger.
    $retry = Payments::refunds()->of($uuid)->amount(Money::of('20.00', 'USD'))->idempotencyKey('mf3')->execute();

    $payment->refresh();

    expect($payment->amountRefunded()->minorUnits())->toBe(2000) // NOT 4000 (exactly once)
        ->and($retry->status())->toBe(PaymentStatus::PartiallyRefunded)
        ->and(PaymentRefund::query()->where('payment_id', $payment->id())->count())->toBe(1)
        ->and($this->driver->callCount('createRefund'))->toBe($callsBefore); // gateway not re-hit
});

// --- cancel: requires_action only + reversal recompute ----------------------

it('cancel throws a clear RefundException for a non-requires_action refund', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');

    // Default createRefund → succeeded.
    Payments::refunds()->of($uuid)->amount(Money::of('10.00', 'USD'))->idempotencyKey('c-1')->execute();
    $re = PaymentRefund::query()->first()->gateway_reference;

    Payments::refunds()->cancel($re);
})->throws(RefundException::class);

it('cancel on a requires_action refund reverses the ledger and fires RefundCanceled', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');

    $canceled = null;
    $this->app->make('events')->listen(RefundCanceled::class, function ($e) use (&$canceled): void {
        $canceled = $e->refund;
    });

    // A requires_action refund still counts against the charge on create.
    $this->driver->program('createRefund', new RefundDetail(
        refundReference: 're_ra_1',
        gatewayReference: 'pi_ra',
        chargeReference: null,
        amount: Money::of('40.00', 'USD'),
        status: RefundStatus::RequiresAction,
        reason: null,
        failureReason: null,
        applicationFeeRefund: null,
        transferReversal: null,
        connectedAccountId: null,
    ));

    Payments::refunds()->of($uuid)->fullAmount()->execute();

    $payment = Payment::query()->where('uuid', $uuid)->first();
    expect($payment->amountRefunded()->minorUnits())->toBe(4000); // counted while requires_action

    // cancelRefund default → canceled; the reversal decrements the ledger back.
    Payments::refunds()->cancel('re_ra_1');

    $payment->refresh();
    $row = PaymentRefund::query()->where('gateway_reference', 're_ra_1')->first();

    expect($payment->amountRefunded()->minorUnits())->toBe(0)
        ->and($payment->status())->toBe(PaymentStatus::Succeeded)
        ->and($row->status)->toBe('canceled')
        ->and($row->canceled_at)->not->toBeNull()
        ->and($canceled)->not->toBeNull()
        ->and($canceled->is($row))->toBeTrue();
});

it('reversal on a canceled partial refund decrements only that refund from the ledger', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');

    // First: a real succeeded partial of 15.
    Payments::refunds()->of($uuid)->amount(Money::of('15.00', 'USD'))->idempotencyKey('p15')->execute();

    // Second: a requires_action partial of 10 (counts while pending action).
    $this->driver->program('createRefund', new RefundDetail(
        refundReference: 're_p10',
        gatewayReference: 'pi_p',
        chargeReference: null,
        amount: Money::of('10.00', 'USD'),
        status: RefundStatus::RequiresAction,
        reason: null,
        failureReason: null,
        applicationFeeRefund: null,
        transferReversal: null,
        connectedAccountId: null,
    ));
    Payments::refunds()->of($uuid)->amount(Money::of('10.00', 'USD'))->idempotencyKey('p10')->execute();

    $payment = Payment::query()->where('uuid', $uuid)->first();
    expect($payment->amountRefunded()->minorUnits())->toBe(2500); // 15 + 10

    // Cancel the 10 → back to 15, still partial.
    Payments::refunds()->cancel('re_p10');

    $payment->refresh();
    expect($payment->amountRefunded()->minorUnits())->toBe(1500)
        ->and($payment->status())->toBe(PaymentStatus::PartiallyRefunded);
});

// --- MF-2: cancel racing a refund.updated(canceled) webhook -------------------

it('MF-2: a cancel racing a refund.updated(canceled) webhook decrements amount_refunded exactly once', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('100.00');

    // Refund A: a real succeeded partial of 30 (counts, and must SURVIVE the race).
    Payments::refunds()->of($uuid)->amount(Money::of('30.00', 'USD'))->idempotencyKey('A')->execute();

    // Refund B: a requires_action partial of 40 (counts while pending action).
    $this->driver->program('createRefund', new RefundDetail(
        refundReference: 're_B',
        gatewayReference: 'pi_B',
        chargeReference: null,
        amount: Money::of('40.00', 'USD'),
        status: RefundStatus::RequiresAction,
        reason: null,
        failureReason: null,
        applicationFeeRefund: null,
        transferReversal: null,
        connectedAccountId: null,
    ));
    Payments::refunds()->of($uuid)->amount(Money::of('40.00', 'USD'))->idempotencyKey('B')->execute();

    $payment = Payment::query()->where('uuid', $uuid)->first();
    expect($payment->amountRefunded()->minorUnits())->toBe(7000); // 30 + 40

    // Model the race: the refund.updated(canceled) webhook lands DURING the
    // cancelRefund() network call. The driver's cancelRefund drives the REAL
    // RefundSync::syncLifecycle (reads the row fresh, decrements the ledger, stamps
    // the row canceled) BEFORE returning the canceled detail — exactly the window
    // the finding describes.
    $this->driver->program('cancelRefund', function (string $ref, ?string $accountId) use ($uuid): RefundDetail {
        $racedPayment = Payment::query()->where('uuid', $uuid)->first();

        app(RefundSync::class)->syncLifecycle('refmgmt', $racedPayment, new NormalizedEvent(
            eventId: 'evt_cancel_B',
            type: 'refund.updated',
            gatewayReference: 'pi_B',
            status: PaymentStatus::Refunded,
            occurredAt: new DateTimeImmutable,
            raw: ['data' => ['object' => [
                'id' => 're_B',
                'amount' => 4000,
                'currency' => 'usd',
                'status' => 'canceled',
            ]]],
        ));

        return new RefundDetail(
            refundReference: $ref,
            gatewayReference: 'pi_B',
            chargeReference: null,
            amount: Money::of('40.00', 'USD'),
            status: RefundStatus::Canceled,
            reason: null,
            failureReason: null,
            applicationFeeRefund: null,
            transferReversal: null,
            connectedAccountId: $accountId,
        );
    });

    Payments::refunds()->cancel('re_B');

    $payment->refresh();

    // EXACTLY once: the webhook decremented 7000 → 3000; the API cancel re-read the
    // FRESH (canceled) status and skipped the second decrement. Without MF-2 the
    // stale in-memory requires_action would decrement again (3000 → clamp 0),
    // erasing refund A's still-valid 3000 and re-firing a spurious lifecycle event.
    expect($payment->amountRefunded()->minorUnits())->toBe(3000)
        ->and($payment->status())->toBe(PaymentStatus::PartiallyRefunded);
});

// --- list local-vs-gateway --------------------------------------------------

it('list is local-first when the module is on (Collection<RefundDetail>, zero gateway calls)', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');
    Payments::refunds()->of($uuid)->amount(Money::of('10.00', 'USD'))->execute();
    Payments::refunds()->of($uuid)->amount(Money::of('10.00', 'USD'))->execute();

    $list = Payments::refunds()->list($uuid);

    expect($list)->toHaveCount(2)
        ->and($list->first())->toBeInstanceOf(RefundDetail::class)
        ->and($this->driver->callCount('listRefunds'))->toBe(0);
});

it('list falls back to the gateway when the module is off', function (): void {
    // Module intentionally NOT loaded.
    $uuid = refundCharge('40.00');

    $this->driver->program('listRefunds', [
        new RefundDetail(
            refundReference: 're_remote_1',
            gatewayReference: 'pi_remote',
            chargeReference: null,
            amount: Money::of('40.00', 'USD'),
            status: RefundStatus::Succeeded,
            reason: null,
            failureReason: null,
            applicationFeeRefund: null,
            transferReversal: null,
            connectedAccountId: null,
        ),
    ]);

    $list = Payments::refunds()->list($uuid);

    expect($list)->toHaveCount(1)
        ->and($list->first())->toBeInstanceOf(RefundDetail::class)
        ->and($list->first()->refundReference)->toBe('re_remote_1')
        ->and($this->driver->callCount('listRefunds'))->toBe(1);
});

// --- degrade-to-primitive ---------------------------------------------------

it('degrades to the frozen refund() primitive when the driver lacks SupportsRefundManagement', function (): void {
    loadPaymentModule('refunds');

    // Swap in a driver that implements ONLY GatewayDriver (no side-interface).
    $prog = new ProgrammableDriver;
    Payments::extend('refmgmt', fn () => $prog);

    $prog->program('createIntent', new GatewayResponse(
        gatewayReference: 'pi_degrade',
        status: PaymentStatus::Succeeded,
        amountCaptured: Money::of('40.00', 'USD'),
        raw: ['prog' => true],
    ));

    $uuid = refundCharge('40.00', key: 'degrade-1');

    $prog->program('refund', new GatewayResponse(
        gatewayReference: 'pi_degrade',
        status: PaymentStatus::Refunded,
        amountRefunded: Money::of('40.00', 'USD'),
        raw: ['id' => 're_degrade_1', 'status' => 'succeeded'],
    ));

    $pending = Payments::refunds()->of($uuid)->fullAmount()->execute();

    expect($pending->status())->toBe(PaymentStatus::Refunded);

    $payment = Payment::query()->where('uuid', $uuid)->first();
    // The frozen primitive path still records exactly one row (via RefundSync).
    expect($payment->amountRefunded()->minorUnits())->toBe(4000)
        ->and(PaymentRefund::query()->where('gateway_reference', 're_degrade_1')->count())->toBe(1);
});

// --- a synchronously failed refund does not move the ledger, fires RefundFailed

it('a synchronously failed refund leaves the ledger untouched and fires RefundFailed', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');

    $failed = null;
    $this->app->make('events')->listen(RefundFailed::class, function ($e) use (&$failed): void {
        $failed = $e->refund;
    });

    $this->driver->program('createRefund', new RefundDetail(
        refundReference: 're_fail_1',
        gatewayReference: 'pi_fail',
        chargeReference: null,
        amount: Money::of('40.00', 'USD'),
        status: RefundStatus::Failed,
        reason: null,
        failureReason: 'charge_already_refunded',
        applicationFeeRefund: null,
        transferReversal: null,
        connectedAccountId: null,
    ));

    $pending = Payments::refunds()->of($uuid)->fullAmount()->execute();

    // Failed refund does not count against the charge — the payment stays Succeeded.
    expect($pending->status())->toBe(PaymentStatus::Succeeded);

    $payment = Payment::query()->where('uuid', $uuid)->first();
    $row = PaymentRefund::query()->where('gateway_reference', 're_fail_1')->first();

    expect($payment->amountRefunded()->minorUnits())->toBe(0)
        ->and($row->status)->toBe('failed')
        ->and($row->failure_reason)->toBe('charge_already_refunded')
        ->and($failed)->not->toBeNull();
});

// --- MAJOR-1: webhook-race adoption preserves the idempotency key ------------

it('MAJOR-1: a retry after a webhook-inserted row is adopted does not re-charge the ledger', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');
    $paymentId = Payment::query()->where('uuid', $uuid)->first()->id();

    // createRefund simulates a concurrent refund.created webhook (RefundSync)
    // landing FIRST: it inserts the winner row for re_race_1 (no idempotency_key)
    // before returning, so stampRow collides on (gateway, gateway_reference) and
    // takes the adoption + orphan-delete path.
    $this->driver->program('createRefund', function (RefundRequest $request) use ($paymentId): RefundDetail {
        PaymentRefund::query()->create([
            'uuid' => (string) Str::orderedUuid(),
            'payment_id' => $paymentId,
            'gateway' => 'refmgmt',
            'gateway_reference' => 're_race_1',
            'amount' => 2000,
            'currency' => 'USD',
            'status' => 'pending',
        ]);

        return new RefundDetail(
            refundReference: 're_race_1',
            gatewayReference: 'pi_race',
            chargeReference: null,
            amount: Money::of('20.00', 'USD'),
            status: RefundStatus::Succeeded,
            reason: null,
            failureReason: null,
            applicationFeeRefund: null,
            transferReversal: null,
            connectedAccountId: null,
        );
    });

    Payments::refunds()->of($uuid)->amount(Money::of('20.00', 'USD'))->idempotencyKey('race-key')->execute();

    $payment = Payment::query()->where('uuid', $uuid)->first();
    expect($payment->amountRefunded()->minorUnits())->toBe(2000)
        ->and(PaymentRefund::query()->where('payment_id', $paymentId)->count())->toBe(1);

    // The adopted winner now carries the row-first key, so a retry with the SAME
    // explicit key short-circuits: no second gateway call, no second ledger move.
    $retry = Payments::refunds()->of($uuid)->amount(Money::of('20.00', 'USD'))->idempotencyKey('race-key')->execute();

    $payment->refresh();
    expect($payment->amountRefunded()->minorUnits())->toBe(2000)
        ->and($retry->status())->toBe(PaymentStatus::PartiallyRefunded)
        ->and(PaymentRefund::query()->where('payment_id', $paymentId)->count())->toBe(1)
        // Gateway hit at most once — the closure only runs on the first attempt.
        ->and($this->driver->callCount('createRefund'))->toBe(1);
});

// --- MAJOR-3: un-ALTERed v1 table degrades instead of fataling ----------------

it('MAJOR-3: module ON but table lacks idempotency_key degrades to an enriched call with no fatal', function (): void {
    // Turn the refunds flag ON but run ONLY the v1 create migration (NOT the Wave-1
    // ALTER), so payment_refunds has NOT-NULL gateway_reference and no
    // idempotency_key — the un-ALTERed state row-first cannot support.
    config()->set('payments.schema.refunds', true);

    $create = require dirname(__DIR__, 2).'/database/migrations/optional/refunds/0001_01_01_100002_create_payment_refunds_table.php';
    $create->up();
    app(SchemaFeatures::class)->flush();

    $uuid = refundCharge('40.00');

    $this->driver->program('createRefund', new RefundDetail(
        refundReference: 're_unaltered_1',
        gatewayReference: 'pi_unaltered',
        chargeReference: null,
        amount: Money::of('40.00', 'USD'),
        status: RefundStatus::Succeeded,
        reason: null,
        failureReason: null,
        applicationFeeRefund: null,
        transferReversal: null,
        connectedAccountId: null,
    ));

    // No QueryException: row-first is skipped, the enriched createRefund still runs.
    $pending = Payments::refunds()->of($uuid)->fullAmount()->execute();

    expect($pending->status())->toBe(PaymentStatus::Refunded);

    $payment = Payment::query()->where('uuid', $uuid)->first();
    expect($payment->amountRefunded()->minorUnits())->toBe(4000)
        // Row-first skipped and stampRow never called → no local row written.
        ->and(PaymentRefund::query()->count())->toBe(0)
        ->and($this->driver->callCount('createRefund'))->toBe(1);
});

// --- MINOR-3: retrieve()/cancel() thread the connected account id -------------

it('MINOR-3: retrieve()/cancel() thread the row connected_account_id to the driver', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');

    // A requires_action refund created UNDER a connected account (explicit override).
    $this->driver->program('createRefund', new RefundDetail(
        refundReference: 're_acct_1',
        gatewayReference: 'pi_acct',
        chargeReference: null,
        amount: Money::of('40.00', 'USD'),
        status: RefundStatus::RequiresAction,
        reason: null,
        failureReason: null,
        applicationFeeRefund: null,
        transferReversal: null,
        connectedAccountId: 'acct_ext',
    ));

    Payments::refunds()->of($uuid)->fullAmount()->onConnectedAccount('acct_ext')->execute();

    $capturedRetrieve = null;
    $this->driver->program('retrieveRefund', function (string $ref, ?string $accountId) use (&$capturedRetrieve): RefundDetail {
        $capturedRetrieve = $accountId;

        return new RefundDetail(
            refundReference: $ref,
            gatewayReference: 'pi_acct',
            chargeReference: null,
            amount: Money::of('40.00', 'USD'),
            status: RefundStatus::RequiresAction,
            reason: null,
            failureReason: null,
            applicationFeeRefund: null,
            transferReversal: null,
            connectedAccountId: $accountId,
        );
    });

    Payments::refunds()->retrieve('re_acct_1');
    expect($capturedRetrieve)->toBe('acct_ext');

    $capturedCancel = null;
    $this->driver->program('cancelRefund', function (string $ref, ?string $accountId) use (&$capturedCancel): RefundDetail {
        $capturedCancel = $accountId;

        return new RefundDetail(
            refundReference: $ref,
            gatewayReference: 'pi_acct',
            chargeReference: null,
            amount: Money::of('40.00', 'USD'),
            status: RefundStatus::Canceled,
            reason: null,
            failureReason: null,
            applicationFeeRefund: null,
            transferReversal: null,
            connectedAccountId: $accountId,
        );
    });

    Payments::refunds()->cancel('re_acct_1');
    expect($capturedCancel)->toBe('acct_ext');
});

// --- NIT-3: refund by an explicit charge --------------------------------------

it('NIT-3: byCharge() sends a RefundRequest with chargeReference set and paymentIntentReference null', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');

    $captured = null;
    $this->driver->program('createRefund', function (RefundRequest $request) use (&$captured): RefundDetail {
        $captured = $request;

        return new RefundDetail(
            refundReference: 're_bychg_1',
            gatewayReference: '',
            chargeReference: $request->chargeReference,
            amount: $request->amount ?? Money::of('10.00', 'USD'),
            status: RefundStatus::Succeeded,
            reason: null,
            failureReason: null,
            applicationFeeRefund: null,
            transferReversal: null,
            connectedAccountId: null,
        );
    });

    Payments::refunds()->of($uuid)
        ->amount(Money::of('10.00', 'USD'))
        ->byCharge('ch_explicit_1')
        ->execute();

    expect($captured)->not->toBeNull()
        ->and($captured->chargeReference)->toBe('ch_explicit_1')
        ->and($captured->paymentIntentReference)->toBeNull();
});

// --- R-MATRIX-TESTGAP: the refund-on-connect matrix, end-to-end (all 3 rows) --
//
// Capture the RefundRequest the driver receives and assert EXACTLY the ratified
// params per charge model (RefundManager::resolveRefundOnConnect). captureNext()
// programs createRefund to snapshot the request and echo a succeeded RefundDetail.

/**
 * Program the driver's createRefund to write the received RefundRequest into
 * $captured (by reference) and echo a succeeded RefundDetail.
 */
function captureNextRefundRequest(RefundManagementDriver $driver, ?RefundRequest &$captured): void
{
    $driver->program('createRefund', function (RefundRequest $request) use (&$captured): RefundDetail {
        $captured = $request;

        return new RefundDetail(
            refundReference: 're_matrix_'.substr(md5($request->idempotencyKey), 0, 8),
            gatewayReference: (string) ($request->paymentIntentReference ?? 'pi_matrix'),
            chargeReference: $request->chargeReference,
            amount: $request->amount ?? Money::of('40.00', 'USD'),
            status: RefundStatus::Succeeded,
            reason: $request->reason,
            failureReason: null,
            applicationFeeRefund: $request->refundApplicationFee ? 'fr_matrix' : null,
            transferReversal: $request->reverseTransfer ? 'trr_matrix' : null,
            connectedAccountId: $request->accountId,
        );
    });
}

it('DIRECT row: ->onConnectedAccount() emits stripe_account acct + refund_application_fee=true + NO reverse_transfer', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');
    $captured = null;
    captureNextRefundRequest($this->driver, $captured);

    Payments::refunds()->of($uuid)->fullAmount()->onConnectedAccount('acct_direct')->execute();

    expect($captured)->not->toBeNull()
        ->and($captured->accountId)->toBe('acct_direct')
        ->and($captured->refundApplicationFee)->toBeTrue()
        ->and($captured->reverseTransfer)->toBeFalse();
});

it('DESTINATION row: ->reverseTransfer() emits reverse_transfer=true + refund_application_fee=true + NO accountId/header', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');
    $captured = null;
    captureNextRefundRequest($this->driver, $captured);

    Payments::refunds()->of($uuid)->fullAmount()->reverseTransfer()->execute();

    expect($captured)->not->toBeNull()
        ->and($captured->reverseTransfer)->toBeTrue()
        ->and($captured->refundApplicationFee)->toBeTrue()
        ->and($captured->accountId)->toBeNull();
});

it('SEPARATE row: a plain platform refund emits NO header, NO reverse_transfer, NO forced application-fee refund', function (): void {
    loadPaymentModule('refunds');

    $uuid = refundCharge('40.00');
    $captured = null;
    captureNextRefundRequest($this->driver, $captured);

    Payments::refunds()->of($uuid)->fullAmount()->execute();

    expect($captured)->not->toBeNull()
        ->and($captured->accountId)->toBeNull()
        ->and($captured->reverseTransfer)->toBeFalse()
        ->and($captured->refundApplicationFee)->toBeFalse();
});

// --- R-REFUND-SEMANTIC: tri-state refund_application_fee ----------------------

it('DIRECT with an EXPLICIT ->refundApplicationFee(false) is RESPECTED (keeps the platform fee); UNSET defaults to true', function (): void {
    loadPaymentModule('refunds');

    // Explicit false — a customer-fault refund that KEEPS the platform fee.
    $uuidA = refundCharge('40.00');
    $capturedA = null;
    captureNextRefundRequest($this->driver, $capturedA);
    Payments::refunds()->of($uuidA)->fullAmount()->onConnectedAccount('acct_x')->refundApplicationFee(false)->execute();
    expect($capturedA)->not->toBeNull()
        ->and($capturedA->refundApplicationFee)->toBeFalse();

    // Unset — the matrix default (true) applies.
    $uuidB = refundCharge('40.00');
    $capturedB = null;
    captureNextRefundRequest($this->driver, $capturedB);
    Payments::refunds()->of($uuidB)->fullAmount()->onConnectedAccount('acct_x')->execute();
    expect($capturedB)->not->toBeNull()
        ->and($capturedB->refundApplicationFee)->toBeTrue();

    // Explicit true — stays true.
    $uuidC = refundCharge('40.00');
    $capturedC = null;
    captureNextRefundRequest($this->driver, $capturedC);
    Payments::refunds()->of($uuidC)->fullAmount()->onConnectedAccount('acct_x')->refundApplicationFee(true)->execute();
    expect($capturedC)->not->toBeNull()
        ->and($capturedC->refundApplicationFee)->toBeTrue();
});
