<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\MyFatoorah;

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;

/**
 * Maps MyFatoorah's status vocabularies onto the package's canonical
 * PaymentStatus (DESIGN §3.7). MyFatoorah has TWO vocabularies that DO NOT match
 * (RESEARCH abstraction risk #3), so this mapper carries TWO tables:
 *
 *  - fromWebhook(): the Webhook V2 vocab (UPPERCASE — PAID/PENDING for the
 *    invoice, SUCCESS/FAILED/AUTHORIZE/CANCELED for the transaction).
 *  - fromInquiry(): the REST GetPaymentStatus vocab (Paid/Pending/Expired/
 *    Canceled for the invoice, Succss|Success/Failed/InProgress for the
 *    per-attempt transaction).
 *
 * Both are DETERMINISTIC and fail LOUD (UnmappedGatewayStatus) on anything
 * unrecognized — like StripeStatusMapper/PaymobStatusMapper, they NEVER guess.
 */
final class MyFatoorahStatusMapper
{
    /**
     * SendPayment 2xx + envelope IsSuccess=true → the created checkout session.
     */
    public function fromCreate(): PaymentStatus
    {
        return PaymentStatus::Created;
    }

    /**
     * Table A — the WEBHOOK vocab (both inputs HMAC-covered upstream). The
     * per-attempt Transaction.Status takes precedence over the Invoice rollup.
     *
     * AUTHORIZE throws (Open Decision 4): the driver disclaims auth-holds, so an
     * AUTHORIZE webhook means a hold-mode merchant account the driver does not
     * model — fail LOUD (500 → MyFatoorah retries → operator alerted) rather than
     * silently mis-state the payment.
     *
     * @param  array<string, mixed>  $context
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromWebhook(?string $invoiceStatus, ?string $transactionStatus, array $context = []): PaymentStatus
    {
        $txn = $transactionStatus ?? '';
        if ($txn !== '') {
            return match ($txn) {
                'SUCCESS' => PaymentStatus::Succeeded,
                'FAILED' => PaymentStatus::Failed,
                'CANCELED' => PaymentStatus::Canceled,
                default => throw UnmappedGatewayStatus::for(
                    'myfatoorah',
                    'Transaction.Status='.$txn,
                    $context,
                ),
            };
        }

        $invoice = $invoiceStatus ?? '';

        return match ($invoice) {
            'PAID' => PaymentStatus::Succeeded,
            'PENDING' => PaymentStatus::Processing,
            default => throw UnmappedGatewayStatus::for(
                'myfatoorah',
                'Invoice.Status='.$invoice,
                $context,
            ),
        };
    }

    /**
     * Table B — the REST GetPaymentStatus vocab. When the invoice rollup is
     * `Pending`, the caller has already resolved the matched InvoiceTransactions[]
     * attempt (by PaymentId — RESEARCH §3) and passes its per-attempt status here.
     *
     * Both `Succss` (the docs' own misspelling) AND `Success` map to Succeeded
     * (Open Decision 5, defensive — sandbox-confirm which live accounts emit).
     *
     * @param  array<string, mixed>  $context
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromInquiry(string $invoiceStatus, ?string $transactionStatus = null, array $context = []): PaymentStatus
    {
        return match ($invoiceStatus) {
            'Paid' => PaymentStatus::Succeeded,
            'Expired' => PaymentStatus::Expired,
            'Canceled' => PaymentStatus::Canceled,
            'Pending' => $this->fromPendingTransaction($transactionStatus, $context),
            default => throw UnmappedGatewayStatus::for(
                'myfatoorah',
                'InvoiceStatus='.$invoiceStatus,
                $context,
            ),
        };
    }

    /**
     * The per-attempt REST status for a still-Pending invoice. No matched attempt
     * (null/empty) means the invoice is genuinely in flight → Processing.
     *
     * @param  array<string, mixed>  $context
     *
     * @throws UnmappedGatewayStatus
     */
    private function fromPendingTransaction(?string $transactionStatus, array $context): PaymentStatus
    {
        $txn = $transactionStatus ?? '';

        return match ($txn) {
            'Succss', 'Success' => PaymentStatus::Succeeded,
            'Failed' => PaymentStatus::Failed,
            'InProgress', '' => PaymentStatus::Processing,
            default => throw UnmappedGatewayStatus::for(
                'myfatoorah',
                'TransactionStatus='.$txn,
                $context,
            ),
        };
    }
}
