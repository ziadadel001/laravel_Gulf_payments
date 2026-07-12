<?php

declare(strict_types=1);

namespace Gulf\Payments\Listeners;

use Gulf\Payments\Contracts\PaymentRepository;
use Gulf\Payments\Contracts\SupportsOrderAuthorization;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Events\PaymentProcessing;
use Gulf\Payments\Exceptions\PaymentDeclinedException;
use Gulf\Payments\GatewayManager;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * The generic, post-commit, config-gated QUEUED reactor for the webhook-driven
 * merchant-authorisation seam (v2.5.0, Tamara — design §3.2). It is the package's
 * FIRST self-listener, registered ONLY by the config-gated TamaraServiceProvider::boot()
 * (so a Stripe/Paymob/MyFatoorah/Tabby-only install registers NOTHING and stays
 * byte-identical), and it keys entirely off the gateway name carried on the event/row
 * + an `instanceof` check, so any future BNPL with the same shape reuses it unchanged.
 *
 * ── Trigger = the EXISTING PaymentProcessing event, by proxy ──────────────────
 * No new PaymentStatus case, no new event. Within Tamara's status mapping
 * `Processing` has exactly ONE source — the `approved` order status — so
 * (gateway has auto_authorise, status == Processing) is a bijective proxy for the
 * `order_approved` webhook. The two-stage gate below (dispatch-time config +
 * handle-time fresh-status + instanceof) makes even a pathological cross-source
 * PaymentProcessing harmless (it would probe-and-409 benignly).
 *
 * ── PURE reactor (Design 2): writes NOTHING to the ledger ─────────────────────
 * authorizeOrder() is a pure outbound command. The LATER `order_authorised`
 * webhook is the SOLE applier of Processing → RequiresCapture, so PaymentAuthorized
 * fires exactly once (deterministically). Had the reactor applied the result, the
 * webhook's same-state re-apply would double-emit PaymentAuthorized nondeterministically
 * (PaymentTransitioner::emitFor has no from===to guard). No write ⇒ no double-emit.
 *
 * ── Failure handling ──────────────────────────────────────────────────────────
 *  - transport / 5xx → GatewayUnavailableException PROPAGATES → the queue retries per
 *    $backoff (1m / 10m / 1h); exhausted tries → failed_jobs + the reconcile backstop
 *    re-emits PaymentProcessing at the next sweep, so the reactor re-fires;
 *  - already-authorised / no-longer-authorisable → PaymentDeclinedException is CAUGHT
 *    and reported benignly (the order advanced some other way — NO retry).
 */
final class AuthorizeApprovedOrder implements ShouldQueue
{
    public int $tries = 3;

    /**
     * 1m / 10m / 1h, then reconcile owns the long tail.
     *
     * @var list<int>
     */
    public array $backoff = [60, 600, 3600];

    public function __construct(
        private readonly GatewayManager $gateways,
        private readonly PaymentRepository $payments,
    ) {}

    /**
     * DISPATCH-TIME gate (Laravel calls shouldQueue() before pushing the job): a
     * cheap per-gateway config read, NO container/driver resolution — so a gateway
     * WITHOUT the auto_authorise flag (Stripe / Paymob / MyFatoorah / Tabby) pushes
     * ZERO jobs for its Processing events. This is also the generic per-gateway gate
     * for any future SupportsOrderAuthorization driver.
     */
    public function shouldQueue(PaymentProcessing $event): bool
    {
        $gateway = $event->payment->gateway();

        // Proper boolean coercion — NEVER a naive (bool) cast. `(bool) config(...)`
        // reads the STRING "false" as true AND casts a present-but-blank env value
        // ('') to false, which silently disabled the whole seam on a zero-code install.
        // A gateway that did not opt in has no auto_authorise key → default false → no
        // enqueue (Stripe/Paymob/MyFatoorah/Tabby push zero jobs). The Tamara config
        // block resolves to a real bool (default-on unless an explicit falsey).
        return filter_var(
            config("payments.gateways.{$gateway}.auto_authorise", false),
            FILTER_VALIDATE_BOOLEAN,
            FILTER_NULL_ON_FAILURE,
        ) ?? false;
    }

    public function handle(PaymentProcessing $event): void
    {
        $snapshot = $event->payment;
        $reference = $snapshot->gatewayReference();

        if ($reference === null || $reference === '') {
            return;
        }

        // Re-read the COMMITTED row fresh from the repository (the queue worker may
        // run seconds later; the order_authorised webhook may already have advanced
        // it). RETURN EARLY unless it is still Processing — the sole-writer webhook
        // owns every progression, so a row that moved on needs no authorise probe.
        $payment = $this->payments->findByReference($reference) ?? $snapshot;

        if ($payment->status() !== PaymentStatus::Processing) {
            return;
        }

        $driver = $this->gateways->gateway($payment->gateway());

        if (! $driver instanceof SupportsOrderAuthorization) {
            // The instanceof is the real gate — a gateway that carries the
            // auto_authorise flag but is not a SupportsOrderAuthorization driver
            // (misconfiguration) simply no-ops rather than erroring.
            return;
        }

        try {
            // PURE outbound command. NO ledger write — the later order_authorised
            // webhook / a reconcile retrieve() lands RequiresCapture.
            $driver->authorizeOrder($reference);
        } catch (PaymentDeclinedException $e) {
            // 409 "already authorised" / no-longer-authorisable: benign, final —
            // the order advanced some other way. Observe it; do NOT retry.
            report($e);
        }
        // A GatewayUnavailableException (transport / 5xx) propagates → the queue
        // retries per $backoff; exhausted tries land in failed_jobs and the
        // reconcile backstop re-emits PaymentProcessing so the reactor re-fires.
    }
}
