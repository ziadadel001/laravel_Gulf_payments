<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Tabby;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;

/**
 * Maps Tabby's payment status onto the package's canonical PaymentStatus
 * (design §3.8). Tabby has ONE status vocabulary spelled in TWO casings — the
 * webhook payload uses lowercase (`"authorized"`), the REST retrieve uses
 * UPPERCASE (`"AUTHORIZED"`) — but they are the SAME words (RESEARCH §12.6). So
 * this is ONE case-folded table, not two, and — like StripeStatusMapper /
 * PaymobStatusMapper / MyFatoorahStatusMapper — it fails LOUD
 * (UnmappedGatewayStatus) on anything unrecognized rather than guessing.
 *
 * The overloaded CLOSED status is Tabby's terminal state for THREE distinct
 * outcomes (full-capture success | zero-capture void | refunded — RESEARCH §4.3);
 * this mapper is the ONE place that disambiguates it, consulting the payment's
 * captures[]/refunds[] sub-arrays so no caller ever re-derives the split.
 *
 * The AUTHORIZED landing is PaymentStatus::RequiresCapture, NOT Authorized
 * (design §10 adjudication): Tabby's manual-capture BNPL auth-hold is the exact
 * real-world condition Paymob already maps to RequiresCapture
 * (PaymobStatusMapper::fromCallback), and the enum's own docblock calls
 * RequiresCapture the "manual-capture auth held" state.
 */
final class TabbyStatusMapper
{
    /**
     * Map a payment object (webhook payload OR REST retrieve — same shape) to a
     * PaymentStatus off its `status` field, case-folded.
     *
     * CREATED is deliberately NOT in the table: a `created` delivery (payment
     * made, buyer not finished) carries no information the initiation row does not
     * already hold, so the PARSER 200-ignores it (returns null) via
     * isIgnorableStatus() BEFORE calling this method (design §3.8/§3.9). If this
     * method is ever reached with CREATED it throws — the package never guesses.
     *
     * @param  array<string, mixed>  $payment  The Tabby payment object.
     * @param  array<string, mixed>  $context  Extra context for a loud failure.
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromPayment(array $payment, array $context = []): PaymentStatus
    {
        $raw = $this->normalize($payment);

        return match ($raw) {
            'AUTHORIZED' => PaymentStatus::RequiresCapture,
            'CLOSED' => $this->disambiguateClosed($payment),
            'REJECTED' => PaymentStatus::Failed,
            'EXPIRED' => PaymentStatus::Expired,
            default => throw UnmappedGatewayStatus::for('tabby', 'status='.$raw, $context),
        };
    }

    /**
     * Whether this payment object reports the ignorable `created` transition — the
     * one status the parser 200-ignores (returns null for) instead of mapping and
     * burning a dedupe slot on noise (design §3.8). Case-folded here so the
     * case-fold discipline lives in ONE place; the parser calls this before
     * fromPayment().
     *
     * @param  array<string, mixed>  $payment  The Tabby payment object.
     */
    public function isIgnorableStatus(array $payment): bool
    {
        return $this->normalize($payment) === 'CREATED';
    }

    /**
     * Map the checkout-session create-response `status` (design §3.1/§3.8) — a
     * DIFFERENT axis from the payment status above. Only the eligibility outcome is
     * mapped: `created` (eligible) → Created, `rejected` (not eligible, a clean
     * 200-decline) → Failed. `expired`/`approved` are tokenized/mobile-SDK-only
     * statuses this driver does not model, so they throw LOUD rather than being
     * guessed (RESEARCH §2).
     *
     * @param  array<string, mixed>  $context  Extra context for a loud failure.
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromCreateSession(string $status, array $context = []): PaymentStatus
    {
        return match (strtolower($status)) {
            'created' => PaymentStatus::Created,
            'rejected' => PaymentStatus::Failed,
            default => throw UnmappedGatewayStatus::for('tabby', 'session_status='.$status, $context),
        };
    }

    /**
     * The UPPERCASE, case-folded `status` string off a payment object — the single
     * point that reconciles the webhook (lowercase) and REST (UPPERCASE) casings.
     *
     * @param  array<string, mixed>  $payment
     */
    private function normalize(array $payment): string
    {
        return strtoupper((string) ($payment['status'] ?? ''));
    }

    /**
     * Resolve Tabby's overloaded CLOSED status (design §3.8) by consulting the
     * captured/refunded ledgers on the payment object:
     *
     *   Σ refunds  > 0                    → Refunded  (the transitioner re-derives
     *                                        Refunded vs PartiallyRefunded from the
     *                                        amount ledger — the mapper never guesses
     *                                        the split)
     *   Σ captures > 0 && Σ refunds == 0  → Succeeded (money moved: full capture,
     *                                        or partial-then-close)
     *   Σ captures == 0                   → Canceled  (the close was a zero-capture
     *                                        void — the customer is refunded in full)
     *
     * Sums are computed via brick/money (Money::of each entry, integer minor
     * units) — deterministic scale, never a binary float. A zero-capture,
     * zero-refund CLOSED never touches the currency, so the void path is
     * currency-parse-safe.
     *
     * @param  array<string, mixed>  $payment
     */
    private function disambiguateClosed(array $payment): PaymentStatus
    {
        $currency = (string) ($payment['currency'] ?? '');
        $captured = $this->sumMinorUnits($payment['captures'] ?? null, $currency);
        $refunded = $this->sumMinorUnits($payment['refunds'] ?? null, $currency);

        if ($refunded > 0) {
            return PaymentStatus::Refunded;
        }

        if ($captured > 0) {
            return PaymentStatus::Succeeded;
        }

        return PaymentStatus::Canceled;
    }

    /**
     * Sum the `amount` fields of a captures[]/refunds[] sub-array as integer minor
     * units. Empty/absent/non-array → 0 without touching the currency (so a
     * captureless void never needs it).
     *
     * @param  mixed  $entries  The captures[] or refunds[] value off the payment.
     */
    private function sumMinorUnits(mixed $entries, string $currency): int
    {
        if (! is_array($entries)) {
            return 0;
        }

        $total = 0;
        foreach ($entries as $entry) {
            if (is_array($entry) && isset($entry['amount'])) {
                $total += Money::of((string) $entry['amount'], $currency)->minorUnits();
            }
        }

        return $total;
    }
}
