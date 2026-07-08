# Recipe: installment payments (invoicing)

An invoice split into N installments is just N ordinary charges against the
`pay_now` (or your renamed `invoice`) flow — each installment is its own
`payments` row, its own idempotency key, its own webhook/state lifecycle. No
new engine concept is needed; the whole recipe is picking the right
**per-installment idempotency key**.

## The idempotency key IS the installment identity

The manager auto-mints a UUIDv7 key when you supply none — fine for a single
charge, but for installments you want a **deterministic, app-owned** key so
retrying the SAME installment (a flaky network, a user double-clicking "Pay")
never double-charges, while installment #2 is free to charge even though
installment #1 already used the same invoice id:

```php
use Gulf\Payments\Data\Money;
use Gulf\Payments\Facades\Payments;

function chargeInstallment(Invoice $invoice, int $installmentNumber, Money $amount): \Gulf\Payments\PendingPayment
{
    return Payments::flow('invoice')
        ->for($invoice)
        ->charge($amount)
        ->idempotencyKey("invoice-{$invoice->id}-installment-{$installmentNumber}")
        ->metadata([
            'invoice_id' => $invoice->id,
            'installment_number' => $installmentNumber,
            'installment_count' => $invoice->installment_count,
        ])
        ->execute();
}
```

Because the key is derived from `(invoice_id, installment_number)` rather
than minted fresh each call:

- calling `chargeInstallment($invoice, 2, ...)` twice (e.g. a retried queue
  job) hits the SAME `payments.idempotency_key` unique constraint and is
  safely deduplicated at the DB level — the second call's `->execute()`
  raises the existing `IdempotencyConflictException` path rather than
  double-charging;
- installment #3 uses a distinct key and charges independently once #2
  settles.

## Scheduling installments

Store `next_installment_at` + `installment_number` on YOUR `invoices`/
`installments` table (this is business data, not universal-schema data — it
does not belong on the `payments` table). A simple scheduled command in your
own app iterates due installments and calls `chargeInstallment()`:

```php
Invoice::query()
    ->whereHas('nextInstallment', fn ($q) => $q->where('due_at', '<=', now()))
    ->each(function (Invoice $invoice) {
        $installment = $invoice->nextInstallment;

        try {
            chargeInstallment($invoice, $installment->number, $installment->amount());
        } catch (\Gulf\Payments\Exceptions\PaymentDeclinedException $e) {
            // your own dunning/notification logic
        }
    });
```

## Off-session installments (card on file)

If the card was saved on the first installment (`setup_future_usage:
off_session`, the same mechanism the `deposit_balance` flow and the
`recurring` flow use), pass `->paymentMethod($savedPmReference)` and
`->customer($customerReference)` and set `params.off_session = true` on the
flow so later installments do not require the customer to be present. See
the `vault` module (`payment_methods`/`payment_customers`) for keeping those
references first-class instead of hand-rolling them in your own columns.
