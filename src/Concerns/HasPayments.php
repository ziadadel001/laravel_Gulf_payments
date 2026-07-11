<?php

declare(strict_types=1);

namespace Gulf\Payments\Concerns;

use Closure;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Models\Payment;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;

/**
 * Pure-read access to a subject's payment ledger rows — the inverse side of
 * Models\Payment::subject() (the polymorphic 'subject' morph). No writes and
 * no new columns: every method reads the existing 'payments' table through
 * the Payment model class configured at config('payments.persistence.model').
 *
 * Mix this trait onto an Eloquent model (Order, Booking, ...) to give it
 * payments()/payment()/isPaid()/etc. Combine with Concerns\Payable for the
 * write-side fluent builder sugar (Payable already `use`s this trait).
 *
 * @mixin Model
 */
trait HasPayments
{
    /**
     * The save_card flow's strategy name (v2.0.0 Wave 2). A save_card row is a
     * zero-amount card-vaulting ledger row (Fable change 1) — it MUST NOT read as a
     * paid charge, so it is EXCLUDED from isPaid()'s paid-state check and from the
     * totalPaid() paid-sum aggregate. Additive-safe: a v1 install has no such rows,
     * so `flow != 'save_card'` matches every row and behavior is byte-identical.
     */
    private const SAVE_CARD_FLOW = 'save_card';

    /**
     * Every payment ledger row for this subject. Unordered by default —
     * payment() below picks the latest explicitly.
     *
     * @return MorphMany<Payment, $this>
     */
    public function payments(): MorphMany
    {
        return $this->morphMany($this->paymentsModelClass(), 'subject');
    }

    /**
     * The most recent payment ledger row for this subject, or null when none
     * exists yet.
     */
    public function payment(): ?Payment
    {
        /** @var Payment|null $payment */
        $payment = $this->payments()->latest('id')->first();

        return $payment;
    }

    /**
     * The latest payment's status, or null when there is no payment yet.
     */
    public function paymentStatus(): ?PaymentStatus
    {
        return $this->payment()?->status();
    }

    /**
     * True once the latest payment has actually collected funds: it is in a
     * successful ledger state AND has a positive captured amount, or its
     * status is Succeeded outright.
     */
    public function isPaid(): bool
    {
        // Fable change 1: a zero-amount save_card row must NOT read as paid, so the
        // paid-state check is evaluated against the latest NON-save_card payment.
        /** @var Payment|null $payment */
        $payment = $this->payments()
            ->where('flow', '!=', self::SAVE_CARD_FLOW)
            ->latest('id')
            ->first();

        if ($payment === null) {
            return false;
        }

        $status = $payment->status();

        return ($status->isSuccessful() && $payment->amountCaptured()->minorUnits() > 0)
            || $status === PaymentStatus::Succeeded;
    }

    /**
     * True while the latest payment is still in flight: it exists, is not
     * yet terminal (failed/canceled/expired/refunded), and is not paid.
     */
    public function isPaymentPending(): bool
    {
        // Fable change 1 (isPaid parity): a zero-amount save_card row moves no
        // money, so it must not read as a pending payment. Mirror isPaid() and
        // evaluate terminality against the latest NON-save_card row.
        /** @var Payment|null $payment */
        $payment = $this->payments()
            ->where('flow', '!=', self::SAVE_CARD_FLOW)
            ->latest('id')
            ->first();

        if ($payment === null) {
            return false;
        }

        return ! $payment->status()->isTerminal() && ! $this->isPaid();
    }

    /**
     * Sum of amount_captured across this subject's payment rows. Fable change 1:
     * save_card rows (zero-amount card vaulting) are EXCLUDED from the paid-sum.
     */
    public function totalPaid(): Money
    {
        return $this->sumLedger(static fn (Payment $payment): Money => $payment->amountCaptured(), excludeSaveCard: true);
    }

    /**
     * Sum of amount_refunded across every payment row for this subject.
     */
    public function totalRefunded(): Money
    {
        return $this->sumLedger(static fn (Payment $payment): Money => $payment->amountRefunded());
    }

    /**
     * @param  Closure(Payment): Money  $column
     */
    private function sumLedger(Closure $column, bool $excludeSaveCard = false): Money
    {
        $query = $this->payments();

        if ($excludeSaveCard) {
            $query->where('flow', '!=', self::SAVE_CARD_FLOW);
        }

        $payments = $query->get();

        if ($payments->isEmpty()) {
            return Money::ofMinor(0, (string) config('payments.money.default_currency', 'USD'));
        }

        /** @var Payment $first */
        $first = $payments->first();
        $total = Money::ofMinor(0, $first->currency());

        foreach ($payments as $payment) {
            $total = $total->plus($column($payment));
        }

        return $total;
    }

    /**
     * @return class-string<Payment>
     */
    private function paymentsModelClass(): string
    {
        /** @var class-string<Payment> $class */
        $class = config('payments.persistence.model', Payment::class);

        return $class;
    }
}
