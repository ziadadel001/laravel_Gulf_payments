<?php

declare(strict_types=1);

namespace Gulf\Payments\Webhooks;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\Metrics;
use Gulf\Payments\Contracts\PaymentFlow;
use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Contracts\PaymentRepository;
use Gulf\Payments\Contracts\SupportsConnectedAccounts;
use Gulf\Payments\Contracts\SupportsReturnConfirmation;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Events\WebhookReceived;
use Gulf\Payments\Events\WebhookUnmatched;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\WebhookEvent;
use Gulf\Payments\Services\ConnectedAccountSync;
use Gulf\Payments\Services\CustomerSync;
use Gulf\Payments\Services\DisputeSync;
use Gulf\Payments\Services\PayoutSync;
use Gulf\Payments\Services\RefundSync;
use Gulf\Payments\Services\TransferSync;
use Gulf\Payments\Services\VaultSync;
use Gulf\Payments\State\PaymentTransitioner;
use Gulf\Payments\Support\NullMetrics;
use Gulf\Payments\Support\PaymentsLogger;
use Gulf\Payments\Support\Redactor;
use Gulf\Payments\Support\StripeRefundPayload;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * The webhook ingress: verify → dedupe → advance → commit → emit (SPEC §5.4).
 *
 * The locked pipeline, in order:
 *   1. resolve the driver named by the {gateway} route segment;
 *   2. $driver->parseWebhook(raw body string, headers)
 *        - bad signature → WebhookSignatureException → 400 (state untouched);
 *        - unrecognized event type → parser returns null → 200 (ignore);
 *   3. event(WebhookReceived) — sync, audit only, pre-transition;
 *   4. inside one DB::transaction:
 *        a. findByReference($event->gatewayReference);
 *        b. no matching row → 202 "unmatched", DO NOT insert a dedupe row
 *           (a webhook that raced ahead of initiate() is re-processed on
 *            redelivery / by ReconcilePendingPayments — the slot is preserved);
 *        c. CLAIM the (gateway,event_id) dedupe slot via insertOrIgnore FIRST so
 *           concurrent identical deliveries serialize on the unique index — a
 *           loser (affected 0) is a 200 duplicate no-op (F7);
 *        d. resolve the flow, advance() it, and apply the event via the
 *           transitioner (the ONLY status/ledger writer);
 *        e. not applied (stale / out-of-order / illegal) → the slot stays claimed
 *           (a redelivery of the same event_id is identical → no-op), still ACK 200.
 *   5. domain events fire after commit (the transitioner already schedules them
 *      via DB::afterCommit), so listeners always observe a durable row.
 *
 * The webhook-before-initiate 202 case (4b) returns BEFORE any dedupe insert, so
 * that event is never consumed and is safely re-processed later. Persisted
 * payloads are redacted (F4) so no PII/PAN is stored at rest.
 */
final class WebhookController
{
    private readonly Metrics $metrics;

    /**
     * $logger and $metrics are OPTIONAL, trailing, and default to no-ops so the
     * controller resolves and behaves identically whether or not the integrator
     * has wired observability. The container auto-resolves PaymentsLogger; Metrics
     * (an interface) falls back to NullMetrics until bound.
     */
    public function __construct(
        private readonly GatewayManager $gateways,
        private readonly PaymentRepository $repository,
        private readonly PaymentTransitioner $transitioner,
        private readonly Dispatcher $events,
        private readonly Container $container,
        private readonly Redactor $redactor,
        private readonly ?PaymentsLogger $logger = null,
        ?Metrics $metrics = null,
    ) {
        $this->metrics = $metrics ?? new NullMetrics;
    }

    public function __invoke(Request $request, string $gateway): Response
    {
        $driver = $this->gateways->gateway($gateway);

        try {
            $event = $driver->parseWebhook($request->getContent(), $request->headers->all());
        } catch (WebhookSignatureException) {
            // Security boundary failure — never touch state.
            $this->meter('payments.webhook.signature_failed', ['gateway' => $gateway]);
            $this->logger?->warning('payments.webhook.signature_failed', ['gateway' => $gateway]);

            return new Response('Invalid signature', Response::HTTP_BAD_REQUEST);
        }

        // Unrecognized / uninteresting event type: acknowledge and ignore.
        if ($event === null) {
            $this->meter('payments.webhook.ignored', ['gateway' => $gateway]);

            return new Response('Ignored', Response::HTTP_OK);
        }

        return $this->ingest($gateway, $event, $driver);
    }

    /**
     * WAVE 4 (return-URL ingress): confirm a payment from a browser return (GET
     * redirect back to the app) for a driver that implements the OPTIONAL
     * SupportsReturnConfirmation side-interface. A driver that does NOT implement
     * it yields a 404 (the frozen GatewayDriver contract is untouched — no core
     * driver is forced to grow a return primitive). Otherwise this reuses the
     * VERBATIM §5.4 pipeline via ingest(): the return event verifies + normalizes
     * exactly like a webhook, claims the SAME deterministic dedupe slot, and
     * passes the state machine — so a browser return and its later webhook
     * redelivery are the same logical event and are applied at most once.
     */
    public function return(Request $request, string $gateway): Response
    {
        $driver = $this->gateways->gateway($gateway);

        if (! $driver instanceof SupportsReturnConfirmation) {
            // This gateway confirms via webhook only — there is no return ingress.
            return new Response('Not Found', Response::HTTP_NOT_FOUND);
        }

        try {
            $event = $driver->parseReturn($request->query(), $request->headers->all());
        } catch (WebhookSignatureException) {
            $this->meter('payments.return.signature_failed', ['gateway' => $gateway]);
            $this->logger?->warning('payments.return.signature_failed', ['gateway' => $gateway]);

            return new Response('Invalid signature', Response::HTTP_BAD_REQUEST);
        }

        if ($event === null) {
            $this->meter('payments.return.ignored', ['gateway' => $gateway]);

            return new Response('Ignored', Response::HTTP_OK);
        }

        return $this->ingest($gateway, $event, $driver);
    }

    /**
     * v2.0.0 Wave 3 (Connect ingress): the SEPARATE connect webhook stream. A
     * driver that implements the OPTIONAL SupportsConnectedAccounts side-interface
     * parses the body against the SEPARATE connect signing secret (NOT the main
     * parseWebhook / webhook secret — dual-secret-on-one-route was REJECTED), and
     * the resulting NormalizedEvent carries the acct_ in $connectedAccountId. A
     * driver without the interface yields 404 (the frozen GatewayDriver contract
     * is untouched). This then REUSES ingest() VERBATIM so the entire §5.4 pipeline
     * is preserved: the acct_ folds into the acct-prefixed dedupe key
     * (claimDedupeSlot), and account.* events route payout-class-style to
     * ConnectedAccountSync (never the transitioner). The route only registers when
     * connect.webhook_secret is non-empty AND webhooks are enabled.
     */
    public function connect(Request $request, string $gateway): Response
    {
        $driver = $this->gateways->gateway($gateway);

        if (! $driver instanceof SupportsConnectedAccounts) {
            // This gateway has no connect stream — there is no connect ingress.
            return new Response('Not Found', Response::HTTP_NOT_FOUND);
        }

        try {
            $event = $driver->parseConnectWebhook($request->getContent(), $request->headers->all());
        } catch (WebhookSignatureException) {
            $this->meter('payments.connect.signature_failed', ['gateway' => $gateway]);
            $this->logger?->warning('payments.connect.signature_failed', ['gateway' => $gateway]);

            return new Response('Invalid signature', Response::HTTP_BAD_REQUEST);
        }

        if ($event === null) {
            $this->meter('payments.connect.ignored', ['gateway' => $gateway]);

            return new Response('Ignored', Response::HTTP_OK);
        }

        return $this->ingest($gateway, $event, $driver);
    }

    /**
     * The shared §5.4 apply pipeline for a normalized event — reused VERBATIM by
     * the webhook POST (__invoke), the return GET (return()), and the connect POST
     * (connect()): audit event → connect/payout-class routing → one DB transaction
     * of findByReference / claim-dedupe / advance / applyEventResult.
     */
    private function ingest(string $gateway, NormalizedEvent $event, GatewayDriver $driver): Response
    {
        $this->meter('payments.webhook.received', ['gateway' => $gateway, 'type' => $event->type]);
        $this->logger?->info('payments.webhook.received', [
            'gateway' => $gateway,
            'type' => $event->type,
            'event_id' => $event->eventId,
            'reference' => $event->gatewayReference,
        ]);

        // Sync, audit-only — fired before any transition so apps can observe raw
        // ingress even for events that end up unmatched or stale.
        $this->events->dispatch(new WebhookReceived($gateway, $event));

        // WAVE 3 (Connect): account.updated / account.application.deauthorized are a
        // SIDE BRANCH (payout-class precedent) — they carry NO payments row to
        // advance, so they route to ConnectedAccountSync and NEVER reach
        // findByReference / the transitioner. Claim-first (gateway, event_id) — the
        // stored id is acct-prefixed (see claimDedupeSlot) so the SAME evt_ id under
        // two different accounts never collides, while a same-account redelivery
        // dedupes. The 202-no-consume guarantee for genuine PAYMENT events is
        // untouched (an account.* event never enters that path).
        if ($this->isConnectAccountEvent($event->type)) {
            return $this->handleConnectAccountEvent($gateway, $event);
        }

        // WAVE 2 item D: payout/fee events (payout.paid/failed/updated) carry NO
        // payment_intent reference at all — a payout aggregates many charges, so
        // there is no payments row to findByReference() against. Route these
        // entirely around the payment-matching pipeline; they still claim their
        // OWN (gateway, event_id) dedupe slot for idempotent redelivery.
        if ($this->isPayoutClassEvent($event->type)) {
            return $this->handlePayoutClassEvent($gateway, $event);
        }

        // v2.0.0 Wave 5 (Money movement): transfer.created/reversed/updated are a
        // SIDE BRANCH (payout-class precedent) — a transfer carries NO payments row
        // to advance (§5.4), so they route to TransferSync and NEVER reach
        // findByReference / the transitioner. transfer.updated is a PURE upsert of
        // amount_reversed/status. Claim-first (gateway, event_id) exactly like
        // payout.*; on the /connect stream the stored id is acct-prefixed.
        if ($this->isTransferClassEvent($event->type)) {
            return $this->handleTransferClassEvent($gateway, $event);
        }

        // WAVE 2 (customers/vault): customer.* (cus_) and payment_method.* (pm_)
        // are a SIDE BRANCH — they carry NO payments row to advance, so they route
        // to CustomerSync/VaultSync and NEVER reach findByReference / the
        // transitioner. Claim-first (gateway, event_id) exactly like payout.*, so
        // the 202-no-consume guarantee for genuine PAYMENT events is untouched
        // (a customer/PM event never enters that path).
        if ($this->isCustomerClassEvent($event->type)) {
            return $this->handleCustomerClassEvent($gateway, $event);
        }

        /** @var Response $response */
        $response = DB::transaction(function () use ($gateway, $event, $driver): Response {
            $record = $this->repository->findByReference($event->gatewayReference);
            $matchedReference = $event->gatewayReference;

            // FOLLOW-UP #1: a hosted Checkout Session row is keyed on the cs_
            // session id (a payment-mode session has no payment_intent at
            // creation), but checkout.session.completed's canonical reference is
            // the pi_. When the primary lookup misses, try the session id carried
            // in the event before giving up; on a hit, remember we matched by it
            // so applyEventResult can upgrade the row cs_ -> pi_.
            if ($record === null) {
                $sessionReference = $this->sessionReference($event);

                if ($sessionReference !== null) {
                    $record = $this->repository->findByReference($sessionReference);

                    if ($record !== null) {
                        $matchedReference = $sessionReference;
                    }
                }
            }

            // v2.2.0 (Paymob): the GENERALIZED alternate-reference fallback — the
            // exact same re-key-on-first-confirmation mechanism as FOLLOW-UP #1
            // above, driver-agnostic. When the canonical reference (and the
            // Stripe-specific session fallback) both miss, try each extra
            // correlation key the parser attached to the event
            // ($event->alternateReferences, e.g. Paymob's [order.id,
            // merchant_order_id]); on a hit, remember we matched by it so
            // applyEventResult upgrades the row's gateway_reference to the event's
            // canonical one (Paymob: order-id -> txn-id). A driver that emits []
            // alternates (every existing driver) skips this loop entirely →
            // byte-identical to before. This runs BEFORE the 202-no-consume gate
            // and BEFORE any dedupe claim, so the §5.4 ordering is unperturbed: it
            // only converts a would-be-unmatched miss into a hit.
            if ($record === null && $event->alternateReferences !== []) {
                foreach ($event->alternateReferences as $alternate) {
                    if (! is_string($alternate) || $alternate === '' || $alternate === $event->gatewayReference) {
                        continue;
                    }

                    $candidate = $this->repository->findByReference($alternate);

                    if ($candidate !== null) {
                        $record = $candidate;
                        $matchedReference = $alternate;

                        break;
                    }
                }
            }

            // (b) webhook-before-initiate: no row yet. 202 and DO NOT consume the
            // dedupe slot, so the redelivery (or reconcile) applies it later. This
            // MUST stay before any dedupe insert to preserve the SPEC §5.4
            // no-consume guarantee for the race.
            if ($record === null) {
                $this->meter('payments.webhook.unmatched', ['gateway' => $gateway]);
                $this->logger?->warning('payments.webhook.unmatched', [
                    'gateway' => $gateway,
                    'reference' => $event->gatewayReference,
                    'event_id' => $event->eventId,
                ]);
                $this->dispatchQuietly(new WebhookUnmatched($gateway, $event->gatewayReference, $event->eventId));

                return new Response('Unmatched', Response::HTTP_ACCEPTED);
            }

            // (c) F7: CLAIM the dedupe slot FIRST via insertOrIgnore so concurrent
            // identical deliveries serialize on the unique (gateway,event_id). The
            // winner (affected === 1) owns processing; a loser (affected === 0) is a
            // duplicate → 200 no-op. This is the authority for dedupe; the previous
            // separate exists() pre-check is redundant and removed.
            if (! $this->claimDedupeSlot($gateway, $event)) {
                $this->meter('payments.webhook.duplicate', ['gateway' => $gateway]);
                $this->logger?->info('payments.webhook.duplicate', [
                    'gateway' => $gateway,
                    'event_id' => $event->eventId,
                ]);

                return new Response('Duplicate', Response::HTTP_OK);
            }

            // WAVE 2 item D: charge.dispute.updated / charge.dispute.closed are
            // DISPUTE-ONLY — they must NEVER reach the transitioner (payment status
            // semantics are unchanged; only dispute.created still flips a payment to
            // Disputed, via the normal path below). Route them to DisputeSync and
            // stop — the dedupe slot is already claimed above.
            if ($this->isDisputeOnlyEvent($event->type)) {
                $this->container->make(DisputeSync::class)->sync($gateway, $record, $event);

                return new Response('OK', Response::HTTP_OK);
            }

            // WAVE 1 (v2.0.0, refunds): refund.created/updated/failed and
            // charge.refund.updated are refund-LIFECYCLE events — they must NEVER
            // reach the transitioner's status apply (charge.refunded remains the
            // sole ledger-UP authority below). Route them to RefundSync::syncLifecycle
            // (which upserts the refund row and, on a failed/canceled reversal,
            // decrements amount_refunded THROUGH the transitioner) and stop — the
            // dedupe slot is already claimed above, so this is dedupe-first and
            // still a 200. Exact isDisputeOnlyEvent precedent.
            if ($this->isRefundLifecycleEvent($event->type)) {
                $this->container->make(RefundSync::class)->syncLifecycle($gateway, $record, $event);

                return new Response('OK', Response::HTTP_OK);
            }

            // (d) resolve the flow + advance it (flow-specific interpretation),
            // then apply the flow's RESULT through the transitioner (state +
            // ledger), keyed by the event for the monotonic guard (SPEC §5.4).
            $result = $this->resolveFlowFor($record)->advance($record, $event, $driver);

            // (e) apply. If NOT applied (stale / out-of-order / illegal) the slot
            // stays claimed: a redelivery of the same event_id is identical and
            // would no-op anyway, and the webhook-before-initiate 202 case already
            // returned above BEFORE any insert, so that guarantee is preserved.
            // $matchedReference lets a cs_-keyed hosted-checkout row be upgraded to
            // its pi_ on completion (FOLLOW-UP #1).
            $applied = $this->transitioner->applyEventResult($record, $result, $event, matchedReference: $matchedReference);

            if ($applied) {
                // WAVE 2 item D: dispute.created ALSO opens the dispute detail row,
                // in addition to (unchanged) flipping the payment to Disputed above.
                if ($event->type === 'charge.dispute.created') {
                    $this->container->make(DisputeSync::class)->sync($gateway, $record, $event);
                }

                // WAVE 2 item A/D: the webhook-path per-refund row(s), additive
                // beside the amount_refunded aggregate the transitioner just applied.
                if ($this->isRefundEvent($event->type)) {
                    $this->recordRefundsFromEvent($gateway, $record, $event);
                }
            }

            return new Response('OK', Response::HTTP_OK);
        });

        return $response;
    }

    /**
     * FOLLOW-UP #1: the hosted Checkout Session's OWN 'cs_...' id carried on a
     * checkout.session.* event, when it differs from the event's canonical
     * reference (the pi_). Used to locate a row keyed on the session id when the
     * pi_ lookup misses. Null for any non-checkout-session event.
     */
    private function sessionReference(NormalizedEvent $event): ?string
    {
        $object = $event->raw['data']['object'] ?? null;

        if (! is_array($object) || ($object['object'] ?? null) !== 'checkout.session') {
            return null;
        }

        $id = $object['id'] ?? null;

        return is_string($id) && $id !== '' && $id !== $event->gatewayReference ? $id : null;
    }

    /**
     * WAVE 2 item D: payout.paid/failed/updated bypass the payment-matching
     * pipeline entirely (see the isPayoutClassEvent() branch in __invoke()) —
     * they still claim the (gateway, event_id) dedupe slot so a redelivered
     * payout webhook does not double-write PayoutSync's rows.
     */
    private function handlePayoutClassEvent(string $gateway, NormalizedEvent $event): Response
    {
        /** @var Response $response */
        $response = DB::transaction(function () use ($gateway, $event): Response {
            if (! $this->claimDedupeSlot($gateway, $event)) {
                $this->meter('payments.webhook.duplicate', ['gateway' => $gateway]);
                $this->logger?->info('payments.webhook.duplicate', [
                    'gateway' => $gateway,
                    'event_id' => $event->eventId,
                ]);

                return new Response('Duplicate', Response::HTTP_OK);
            }

            // v2.0.0 Wave 5: a connected-account payout observed on the /connect
            // stream carries $event->connectedAccountId — threaded so PayoutSync
            // records the acct into the guarded connected_account_id column (a
            // platform payout on the main stream carries null and is unaffected).
            $this->container->make(PayoutSync::class)->sync($gateway, $event, $event->connectedAccountId);

            return new Response('OK', Response::HTTP_OK);
        });

        return $response;
    }

    /**
     * v2.0.0 Wave 5 (Money movement): the transfer-class SIDE BRANCH — mirrors
     * handlePayoutClassEvent(). Claims the (gateway, event_id) dedupe slot FIRST
     * (acct-prefixed on the /connect stream) so a redelivery no-ops, then routes
     * transfer.created/reversed/updated to TransferSync (the SOLE writer of
     * payment_transfers). It NEVER findByReference()s a payments row and NEVER
     * touches the transitioner; transfer.updated is a PURE upsert of
     * amount_reversed/status. The tenant is resolved from the current
     * TenantResolver (null single-tenant).
     */
    private function handleTransferClassEvent(string $gateway, NormalizedEvent $event): Response
    {
        /** @var Response $response */
        $response = DB::transaction(function () use ($gateway, $event): Response {
            if (! $this->claimDedupeSlot($gateway, $event)) {
                $this->meter('payments.webhook.duplicate', ['gateway' => $gateway]);
                $this->logger?->info('payments.webhook.duplicate', [
                    'gateway' => $gateway,
                    'event_id' => $event->eventId,
                    'connected_account' => $event->connectedAccountId,
                ]);

                return new Response('Duplicate', Response::HTTP_OK);
            }

            $this->container->make(TransferSync::class)
                ->syncFromWebhook($gateway, $event, $this->gateways->currentTenantId());

            return new Response('OK', Response::HTTP_OK);
        });

        return $response;
    }

    /**
     * WAVE 2 (customers/vault): the customer-class SIDE BRANCH — mirrors
     * handlePayoutClassEvent(). Claims the (gateway, event_id) dedupe slot FIRST so
     * a redelivery no-ops (never double-writes CustomerSync/VaultSync rows), then
     * routes customer.* to CustomerSync and payment_method.* to VaultSync. It NEVER
     * findByReference()s a payments row and NEVER touches the transitioner. The
     * tenant is resolved from the current TenantResolver (null single-tenant) —
     * platform customers are account-local in v2.0.0.
     */
    private function handleCustomerClassEvent(string $gateway, NormalizedEvent $event): Response
    {
        /** @var Response $response */
        $response = DB::transaction(function () use ($gateway, $event): Response {
            if (! $this->claimDedupeSlot($gateway, $event)) {
                $this->meter('payments.webhook.duplicate', ['gateway' => $gateway]);
                $this->logger?->info('payments.webhook.duplicate', [
                    'gateway' => $gateway,
                    'event_id' => $event->eventId,
                ]);

                return new Response('Duplicate', Response::HTTP_OK);
            }

            $tenantId = $this->gateways->currentTenantId();

            if (str_starts_with($event->type, 'customer.')) {
                $this->container->make(CustomerSync::class)->syncFromWebhook($gateway, $event, $tenantId);
            } else {
                $this->container->make(VaultSync::class)->syncFromWebhook($gateway, $event, $tenantId);
            }

            return new Response('OK', Response::HTTP_OK);
        });

        return $response;
    }

    /**
     * WAVE 3 (Connect): the account-class SIDE BRANCH — mirrors
     * handlePayoutClassEvent / handleCustomerClassEvent. Claims the (gateway,
     * event_id) dedupe slot FIRST (with the acct-prefixed stored id) so a
     * redelivery no-ops, then routes the account.* event to ConnectedAccountSync.
     * It NEVER findByReference()s a payments row and NEVER touches the transitioner.
     * The tenant is resolved from the current TenantResolver (null single-tenant).
     */
    private function handleConnectAccountEvent(string $gateway, NormalizedEvent $event): Response
    {
        /** @var Response $response */
        $response = DB::transaction(function () use ($gateway, $event): Response {
            if (! $this->claimDedupeSlot($gateway, $event)) {
                $this->meter('payments.webhook.duplicate', ['gateway' => $gateway]);
                $this->logger?->info('payments.webhook.duplicate', [
                    'gateway' => $gateway,
                    'event_id' => $event->eventId,
                    'connected_account' => $event->connectedAccountId,
                ]);

                return new Response('Duplicate', Response::HTTP_OK);
            }

            $this->container->make(ConnectedAccountSync::class)
                ->syncFromWebhook($gateway, $event, $this->gateways->currentTenantId());

            return new Response('OK', Response::HTTP_OK);
        });

        return $response;
    }

    /**
     * WAVE 2 item A/D: upsert every refund entry findable in the event's
     * data.object (a bare Refund object for charge.refund.updated, or the
     * refunds.data[] list carried by the Charge object for charge.refunded).
     */
    private function recordRefundsFromEvent(string $gateway, PaymentRecord $record, NormalizedEvent $event): void
    {
        $object = $event->raw['data']['object'] ?? null;

        if (! is_array($object)) {
            return;
        }

        $refundSync = $this->container->make(RefundSync::class);

        foreach (StripeRefundPayload::entries($object) as $entry) {
            $refundSync->upsert(
                payment: $record,
                gateway: $gateway,
                reference: $entry['reference'],
                amount: Money::ofMinor($entry['amount'], $entry['currency']),
                status: $entry['status'],
                reason: $entry['reason'],
                eventId: $event->eventId,
            );
        }
    }

    private function isDisputeOnlyEvent(string $type): bool
    {
        return $type === 'charge.dispute.updated' || $type === 'charge.dispute.closed';
    }

    /**
     * WAVE 1 (refunds): the refund-lifecycle events routed to the
     * RefundSync::syncLifecycle side branch (never the transitioner). Note
     * charge.refund.updated moved HERE from isRefundEvent this wave — only
     * charge.refunded (the absolute ledger-UP authority) stays on the main
     * transitioner path.
     */
    private function isRefundLifecycleEvent(string $type): bool
    {
        return $type === 'refund.created'
            || $type === 'refund.updated'
            || $type === 'refund.failed'
            || $type === 'charge.refund.updated';
    }

    private function isRefundEvent(string $type): bool
    {
        return $type === 'charge.refunded';
    }

    private function isPayoutClassEvent(string $type): bool
    {
        return str_starts_with($type, 'payout.');
    }

    /**
     * v2.0.0 Wave 5 (Money movement): the transfer-class side-branch types routed
     * to TransferSync (payout-class-style; never the transitioner). Only the three
     * subtypes the sync actually consumes are handled; any other transfer.* falls
     * to the parser's null-ignore (a clean 200) — never a payment mutation (§5.4).
     */
    private function isTransferClassEvent(string $type): bool
    {
        return $type === 'transfer.created'
            || $type === 'transfer.reversed'
            || $type === 'transfer.updated';
    }

    /**
     * WAVE 2 (customers/vault): the customer-class side-branch types —
     * customer.created/updated/deleted (cus_) + payment_method.attached/detached/
     * automatically_updated (pm_). setup_intent.* is deliberately NOT here: it is
     * MAINLINE (a save_card row keyed on the seti_ is advanced by the transitioner
     * exactly like a payment_intent.*).
     */
    private function isCustomerClassEvent(string $type): bool
    {
        return $type === 'customer.created'
            || $type === 'customer.updated'
            || $type === 'customer.deleted'
            || $type === 'payment_method.attached'
            || $type === 'payment_method.detached'
            || $type === 'payment_method.automatically_updated';
    }

    /**
     * WAVE 3 (Connect): the account-class connect events consumed this wave.
     * account.updated upserts the local mirror; account.application.deauthorized
     * stamps deauthorized_at. Other connect event classes (transfer, payout, pi_
     * and charge events on the connect stream) have NO handler in Wave 3 and fall
     * to the existing unmatched/ignored path (safe — no connect charges exist yet).
     */
    private function isConnectAccountEvent(string $type): bool
    {
        return $type === 'account.updated'
            || $type === 'account.application.deauthorized';
    }

    /**
     * Atomically claim the (gateway, event_id) dedupe slot via insertOrIgnore.
     * Returns true when THIS delivery inserted the row (affected === 1), false
     * when a concurrent/prior delivery already owns it. The payload is redacted
     * (F4) before persistence so no PII/PAN is stored at rest.
     *
     * WAVE 3 (Connect): the STORED event_id is acct-prefixed for a connect-stream
     * event ("$acct:$evt") and the raw evt_ id otherwise. This is ZERO core
     * migration — the (gateway, event_id) unique still holds — and the ONLY change
     * is the inserted VALUE: the SAME evt_ id delivered under two different
     * connected accounts composes two DISTINCT stored ids (both processed), while a
     * same-account redelivery composes the identical string and dedupes on the
     * unique. Platform (main-stream) events carry connectedAccountId === null and
     * store the raw evt_ id BYTE-IDENTICALLY to before this wave.
     */
    private function claimDedupeSlot(string $gateway, NormalizedEvent $event): bool
    {
        $now = now();

        // Treat an EMPTY-STRING connectedAccountId the same as null so a custom
        // driver that passes "" yields the bare $evt (platform byte-identity),
        // never a ":$evt" compose. Stripe's parser already coerces "" -> null, so
        // its behaviour is byte-identical; the genuine non-empty case (the ratified
        // "$acct:$evt" compose) is unchanged.
        $storedEventId = $event->connectedAccountId !== null && $event->connectedAccountId !== ''
            ? $event->connectedAccountId.':'.$event->eventId
            : $event->eventId;

        $affected = WebhookEvent::query()->insertOrIgnore([
            'gateway' => $gateway,
            'event_id' => $storedEventId,
            'type' => $event->type,
            'payload' => json_encode($this->redactor->redact($event->raw)),
            'processed_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $affected === 1;
    }

    /**
     * Increment a metric defensively — a metrics driver must never break ingress.
     *
     * @param  array<string, string>  $tags
     */
    private function meter(string $name, array $tags = []): void
    {
        try {
            $this->metrics->increment($name, 1, $tags);
        } catch (\Throwable) {
            // never throw from instrumentation
        }
    }

    /**
     * Dispatch an operational event defensively, after commit (mirroring the
     * transitioner). A listener failure must never break the webhook response.
     */
    private function dispatchQuietly(object $event): void
    {
        try {
            DB::afterCommit(function () use ($event): void {
                $this->events->dispatch($event);
            });
        } catch (\Throwable) {
            // never throw from instrumentation
        }
    }

    /**
     * Resolve the PaymentFlow strategy the record was created under.
     */
    private function resolveFlowFor(PaymentRecord $record): PaymentFlow
    {
        $class = $this->gateways->flowClassFor($record->strategy());

        if ($class === null) {
            throw new \RuntimeException(
                "No flow strategy registered for [{$record->strategy()}] to advance webhook."
            );
        }

        /** @var PaymentFlow $flow */
        $flow = $this->container->make($class);

        return $flow;
    }
}
