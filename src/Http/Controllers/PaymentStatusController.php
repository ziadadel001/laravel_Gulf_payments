<?php

declare(strict_types=1);

namespace Gulf\Payments\Http\Controllers;

use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Contracts\PaymentRepository;
use Gulf\Payments\Contracts\SupportsConnectedAccountScoping;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\GatewayManager;
use Gulf\Payments\Models\PaymentStatusTransition;
use Gulf\Payments\Support\Redactor;
use Gulf\Payments\Support\SchemaFeatures;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The AUTH-GATED, default-OFF status endpoint (WAVE3_BRIEF item C). NEVER
 * registered by core: routes/status.php names this controller but is only
 * loaded by the integrator when config('payments.http.status_endpoint.enabled')
 * is true, and that same route file refuses to register unless the configured
 * middleware includes an auth guard (core never ships an unauthenticated
 * money-data route — FABLE_ROADMAP.md's merge rule).
 *
 * Returns exactly the shape resources/js/confirm.js consumes:
 *   { uuid, status, requires_action, client_secret, redirect_url }
 * plus, when the opt-in 'audit' schema module is installed, a `timeline` of
 * every applied status transition.
 *
 * Redaction is SURGICAL, not blanket: Support\Redactor's sensitive-key list
 * matches on the substring "secret" (it exists to scrub raw provider
 * payloads/logs), which would blindly nuke `client_secret` — the ONE value
 * this endpoint exists to hand to the client-side gateway SDK for 3DS/SCA
 * confirmation. Only the `timeline` (the one substructure that could grow
 * arbitrary/future fields) is passed through Redactor::redact(); the four
 * curated top-level fields are hand-built by this controller from typed
 * values (an enum, a bool, a client_secret token, a URL) and are never raw
 * provider payload, so they are returned as-is.
 *
 * requires_action / client_secret / redirect_url are NOT persisted columns —
 * they only exist transiently on the FlowResult returned at execute() time.
 * When the record's CURRENT status is RequiresAction this controller calls
 * the driver's frozen retrieve() primitive to reconstruct a fresh next-action
 * (a real Stripe client_secret can be reused safely; it is unaffected by
 * being fetched again). This is best-effort: a gateway call failure degrades
 * to requires_action=true with null client_secret/redirect_url rather than a
 * 500, so a flaky upstream never breaks the status page.
 */
final class PaymentStatusController
{
    public function __invoke(
        Request $request,
        string $uuid,
        PaymentRepository $repository,
        GatewayManager $gateways,
        Redactor $redactor,
        SchemaFeatures $schema,
    ): JsonResponse {
        $record = $repository->findByUuid($uuid);

        if ($record === null) {
            return response()->json(['message' => 'Payment not found.'], 404);
        }

        [$requiresAction, $clientSecret, $redirectUrl] = $this->resolveNextAction($record, $gateways);

        $body = [
            'uuid' => $record->uuid(),
            'status' => $record->status()->value,
            'requires_action' => $requiresAction,
            'client_secret' => $clientSecret,
            'redirect_url' => $redirectUrl,
        ];

        if ($schema->enabled('audit')) {
            // Redact only the timeline substructure (see the class docblock for
            // why the top-level fields — including client_secret — are not
            // blanket-redacted).
            $body['timeline'] = $redactor->redact(['timeline' => $this->timelineFor($record)])['timeline'];
        }

        return response()->json($body);
    }

    /**
     * @return array{0: bool, 1: ?string, 2: ?string}
     */
    private function resolveNextAction(PaymentRecord $record, GatewayManager $gateways): array
    {
        if ($record->status() !== PaymentStatus::RequiresAction) {
            return [false, null, null];
        }

        $reference = $record->gatewayReference();

        if ($reference === null || $reference === '') {
            // requires_action but no reference yet is honest, even without a
            // reconstructable next-action.
            return [true, null, null];
        }

        try {
            $driver = $gateways->gateway($record->gateway());

            // WAVE 4.1 (Ruling A): scope the SCA next-action poll to a DIRECT-charge
            // row's connected account so retrieve() replays the Stripe-Account
            // header (the pi_ lives ON the connected account). Armed unconditionally
            // (null on non-direct rows) so a cached driver never leaks scope.
            if ($driver instanceof SupportsConnectedAccountScoping) {
                $driver->forConnectedAccount($record->connectedAccountId());
            }

            $action = $driver->retrieve($reference)->action();
        } catch (\Throwable) {
            // Best-effort: a flaky upstream must not break the status page.
            return [true, null, null];
        }

        if ($action === null) {
            return [true, null, null];
        }

        return [true, $action->clientSecret, $action->url === '' ? null : $action->url];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function timelineFor(PaymentRecord $record): array
    {
        $paymentId = $record->id();

        if ($paymentId === null) {
            return [];
        }

        return array_values(PaymentStatusTransition::query()
            ->where('payment_id', $paymentId)
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->map(static fn (PaymentStatusTransition $row): array => [
                'from_status' => $row->from_status,
                'to_status' => $row->to_status,
                'cause' => $row->cause,
                'occurred_at' => $row->occurred_at?->toIso8601String(),
                'amount_captured_after' => $row->amount_captured_after,
                'amount_refunded_after' => $row->amount_refunded_after,
            ])
            ->all());
    }
}
