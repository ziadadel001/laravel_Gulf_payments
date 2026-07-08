<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Stripe;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Exceptions\GatewaySdkMissing;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Stripe\Refund;
use Stripe\StripeClient;
use Stripe\StripeObject;

/**
 * The Stripe implementation of the frozen GatewayDriver contract (SPEC §6.1).
 *
 * It exposes orchestration PRIMITIVES only; flows compose them. Each primitive
 * maps to a StripeClient call, catches ApiErrorException and rethrows via the
 * StripeErrorMapper, and wraps the raw Stripe object into a GatewayResponse via
 * wrap(). brick/money already yields integer minor units in Stripe's expected
 * shape (including 3-decimal KWD/BHD/OMR and zero-decimal JPY), so no bespoke
 * exponent handling lives here.
 *
 * Idempotency: the per-request options carry an idempotency_key ONLY when the
 * FlowContext key is non-empty; when idempotency is disabled the manager passes
 * '' and this driver omits the header entirely.
 */
final class StripeGateway implements GatewayDriver
{
    /**
     * The pinned Stripe API version. Unpinned packages break silently when
     * Stripe rotates an account default; this constant is the single pin, and is
     * env-overridable through StripeConfig::$apiVersion.
     */
    public const API_VERSION = '2025-08-27.basil';

    public function __construct(
        private readonly StripeClient $stripe,
        private readonly StripeConfig $config,
        private readonly StripeStatusMapper $status,
        private readonly StripeErrorMapper $errors,
    ) {
        $this->guardSdk();
    }

    public function name(): string
    {
        return 'stripe';
    }

    /**
     * Stripe is the fullest-featured reference driver — it supports every
     * capability in the enum.
     */
    public function supports(Capability $capability): bool
    {
        return true;
    }

    public function createIntent(FlowContext $ctx): GatewayResponse
    {
        try {
            $intent = $this->stripe->paymentIntents->create(
                $this->paymentIntentParams($ctx),
                $this->requestOptions($ctx->idempotencyKey),
            );

            return $this->wrapPaymentIntent($intent);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        try {
            $session = $this->stripe->checkout->sessions->create(
                $this->checkoutSessionParams($ctx),
                $this->requestOptions($ctx->idempotencyKey),
            );

            return $this->wrapCheckoutSession($session);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function authorize(FlowContext $ctx): GatewayResponse
    {
        try {
            $params = $this->paymentIntentParams($ctx);
            $params['capture_method'] = 'manual';

            $intent = $this->stripe->paymentIntents->create(
                $params,
                $this->requestOptions($ctx->idempotencyKey),
            );

            return $this->wrapPaymentIntent($intent);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    /**
     * A retried/concurrent capture must not double-act, so a DETERMINISTIC
     * idempotency key derived from the reference + amount is sent. Two captures of
     * the SAME amount on the SAME intent share a key and Stripe dedupes the
     * second (the intended safety); a distinct amount yields a distinct key.
     */
    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        try {
            $params = [];
            if ($amount !== null) {
                $params['amount_to_capture'] = $amount->minorUnits();
            }

            $key = 'cap:'.$gatewayReference.':'.($amount?->minorUnits() ?? 'full');

            $intent = $this->stripe->paymentIntents->capture(
                $gatewayReference,
                $params,
                $this->requestOptions($key),
            );

            return $this->wrapPaymentIntent($intent);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    /**
     * A retried void carries a deterministic idempotency key so a concurrent
     * duplicate cancel is deduped by Stripe rather than double-acting.
     */
    public function void(string $gatewayReference): GatewayResponse
    {
        try {
            $key = 'void:'.$gatewayReference;

            $intent = $this->stripe->paymentIntents->cancel(
                $gatewayReference,
                [],
                $this->requestOptions($key),
            );

            return $this->wrapPaymentIntent($intent);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    /**
     * A DETERMINISTIC idempotency key (reference + amount + reason) prevents a
     * retried/concurrent refund from double-refunding (money-losing).
     *
     * ACCEPTED LIMITATION: two DISTINCT partial refunds of the SAME amount+reason
     * on the SAME intent share a key, so Stripe dedupes the second. A caller that
     * legitimately needs two identical partial refunds must vary the $reason or
     * refund via the raw driver with their own request options.
     */
    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        try {
            $params = ['payment_intent' => $gatewayReference];
            if ($amount !== null) {
                $params['amount'] = $amount->minorUnits();
            }
            if ($reason !== null) {
                $params['reason'] = $reason;
            }

            $key = 'refund:'.$gatewayReference.':'.($amount?->minorUnits() ?? 'full').':'.($reason ?? '');

            $refund = $this->stripe->refunds->create($params, $this->requestOptions($key));

            return $this->wrapRefund($refund);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function retrieve(string $gatewayReference): GatewayResponse
    {
        try {
            $intent = $this->stripe->paymentIntents->retrieve(
                $gatewayReference,
                ['expand' => ['latest_charge.balance_transaction']],
            );

            return $this->wrapPaymentIntent($intent);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        return (new StripeWebhookParser($this->config, $this->status))->parse($payload, $headers);
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentIntentParams(FlowContext $ctx): array
    {
        $params = array_filter([
            'amount' => $ctx->amount->minorUnits(),
            'currency' => strtolower($ctx->amount->currency()),
            'customer' => $ctx->customer?->reference,
            'payment_method' => $ctx->paymentMethod,
            'confirm' => $ctx->paymentMethod !== null ? true : null,
            'capture_method' => ($ctx->params['capture'] ?? 'automatic') === 'manual' ? 'manual' : 'automatic',
            'metadata' => $ctx->metadata + ['pkg_idem' => $ctx->idempotencyKey],
        ], static fn (mixed $value): bool => $value !== null);

        // Off-session save-card (deposit_balance): persist the PM for later
        // balance charges and mark the intent off-session when confirming now.
        if ($ctx->offSession === true) {
            $params['setup_future_usage'] = 'off_session';
            if (($params['confirm'] ?? false) === true) {
                $params['off_session'] = true;
            }
        }

        // When no explicit PM is provided we let Stripe surface its automatic
        // payment methods (redirect/3DS driven client-side).
        if ($ctx->paymentMethod === null) {
            $params['automatic_payment_methods'] = ['enabled' => true];
        }

        return $params + $ctx->gatewayOptions;
    }

    /**
     * @return array<string, mixed>
     */
    private function checkoutSessionParams(FlowContext $ctx): array
    {
        $params = array_filter([
            'mode' => $ctx->params['mode'] ?? 'payment',
            'success_url' => $ctx->returnUrl ?? ($ctx->params['success_url'] ?? null),
            'cancel_url' => $ctx->cancelUrl ?? ($ctx->params['cancel_url'] ?? null),
            'customer' => $ctx->customer?->reference,
            'client_reference_id' => $ctx->idempotencyKey !== '' ? $ctx->idempotencyKey : null,
            'metadata' => $ctx->metadata + ['pkg_idem' => $ctx->idempotencyKey],
            'line_items' => [[
                'price_data' => [
                    'currency' => strtolower($ctx->amount->currency()),
                    'unit_amount' => $ctx->amount->minorUnits(),
                    'product_data' => ['name' => $ctx->params['product_name'] ?? 'Payment'],
                ],
                'quantity' => 1,
            ]],
        ], static fn (mixed $value): bool => $value !== null);

        return $params + $ctx->gatewayOptions;
    }

    /**
     * Per-request options. The idempotency key is included ONLY when non-empty;
     * an empty key (idempotency disabled) omits the header entirely.
     *
     * @return array<string, string>
     */
    private function requestOptions(string $idempotencyKey): array
    {
        return $idempotencyKey !== '' ? ['idempotency_key' => $idempotencyKey] : [];
    }

    private function wrapPaymentIntent(PaymentIntent $intent): GatewayResponse
    {
        $currency = strtoupper((string) $intent->currency);
        $status = $this->status->fromPaymentIntentStatus(
            (string) $intent->status,
            ['gateway_reference' => $intent->id],
        );

        $amountAuthorized = null;
        $amountCaptured = null;

        // amount_capturable > 0 => funds are authorized/held; amount_received is
        // the captured total.
        if (($intent->amount_capturable ?? 0) > 0) {
            $amountAuthorized = Money::ofMinor((int) $intent->amount_capturable, $currency);
        }
        if (($intent->amount_received ?? 0) > 0) {
            $amountCaptured = Money::ofMinor((int) $intent->amount_received, $currency);
        }

        return new GatewayResponse(
            gatewayReference: (string) $intent->id,
            status: $status,
            amountAuthorized: $amountAuthorized,
            amountCaptured: $amountCaptured,
            amountRefunded: null,
            action: $this->actionForIntent($intent),
            raw: $intent->toArray(),
        );
    }

    private function wrapCheckoutSession(CheckoutSession $session): GatewayResponse
    {
        $status = $this->status->fromCheckoutSessionStatus(
            (string) ($session->status ?? 'open'),
            ['gateway_reference' => $session->id],
        );

        $reference = $this->paymentIntentReference($session->payment_intent) ?? (string) $session->id;

        $action = null;
        if (is_string($session->url) && $session->url !== '') {
            $action = new RedirectAction(url: $session->url);
        }

        return new GatewayResponse(
            gatewayReference: $reference,
            status: $status,
            action: $action,
            raw: $session->toArray(),
        );
    }

    private function wrapRefund(Refund $refund): GatewayResponse
    {
        $currency = strtoupper((string) $refund->currency);
        $reference = $this->paymentIntentReference($refund->payment_intent) ?? (string) $refund->id;

        return new GatewayResponse(
            gatewayReference: $reference,
            status: null,
            amountRefunded: Money::ofMinor((int) $refund->amount, $currency),
            raw: $refund->toArray(),
        );
    }

    /**
     * Build the gateway-agnostic next-action VO from a Stripe next_action /
     * client_secret. Stripe SCA is finished client-side with the client_secret;
     * a redirect_to_url action carries an explicit URL.
     */
    private function actionForIntent(PaymentIntent $intent): ?RedirectAction
    {
        $clientSecret = is_string($intent->client_secret) ? $intent->client_secret : null;

        $nextAction = $intent->next_action;
        $redirectUrl = null;
        if ($nextAction instanceof StripeObject) {
            $redirect = $nextAction->redirect_to_url ?? null;
            if ($redirect instanceof StripeObject && is_string($redirect->url ?? null)) {
                $redirectUrl = $redirect->url;
            }
        }

        if ($redirectUrl !== null) {
            return new RedirectAction(url: $redirectUrl, clientSecret: $clientSecret);
        }

        // No redirect but confirmation still pending client-side: surface the
        // client_secret so the front-end SDK can complete SCA.
        if ($clientSecret !== null && $intent->status === 'requires_action') {
            return new RedirectAction(url: '', clientSecret: $clientSecret);
        }

        return null;
    }

    /**
     * Normalize an expandable payment_intent field (string id or object) to its
     * "pi_..." id so the ledger keys consistently across event shapes.
     */
    private function paymentIntentReference(mixed $paymentIntent): ?string
    {
        if (is_string($paymentIntent) && $paymentIntent !== '') {
            return $paymentIntent;
        }

        if ($paymentIntent instanceof PaymentIntent) {
            return (string) $paymentIntent->id;
        }

        return null;
    }

    private function guardSdk(): void
    {
        if (! class_exists(StripeClient::class)) {
            throw GatewaySdkMissing::for('stripe', 'stripe/stripe-php', '^16.0');
        }
    }
}
