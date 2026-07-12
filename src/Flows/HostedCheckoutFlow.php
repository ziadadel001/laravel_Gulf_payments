<?php

declare(strict_types=1);

namespace Gulf\Payments\Flows;

use Gulf\Payments\Contracts\DescribesParams;
use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\PaymentFlow;
use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\FlowResult;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\ParamSchema;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\ActionType;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\FlowResultType;
use Gulf\Payments\Enums\PaymentStatus;

/**
 * The "hosted checkout" strategy (Fable roadmap): send the customer to a gateway
 * hosted payment page (Stripe Checkout / pay-by-link), then confirm asynchronously.
 *
 * This wires the already-shipped createCheckoutSession primitive +
 * Capability::HostedCheckout + the checkout.session.* webhook mapping — all of
 * which existed with zero consumers. It unlocks e-commerce redirect checkout,
 * pay-by-link donations, and invoicing at once; integration collapses to
 * redirect($pending->redirectUrl()).
 *
 * Lifecycle (zero new PaymentStatus cases, zero migrations):
 *   Created ─initiate()→ Redirect (RedirectAction{url, ActionType::Redirect})
 *           ─checkout.session.completed→ Processing (money not yet moved)
 *           ─payment_intent.succeeded→   Succeeded
 *           ─checkout.session.expired→   Expired
 *
 * checkout.session.completed is deliberately NOT treated as paid — the money-moved
 * truth is payment_intent.succeeded (mirrors the existing Stripe mapping). The
 * normalized event already carries these mapped statuses; advance() passes them
 * through with the right FlowResultType.
 */
final class HostedCheckoutFlow implements DescribesParams, PaymentFlow
{
    public static function name(): string
    {
        return 'hosted_checkout';
    }

    public function initiate(FlowContext $ctx, GatewayDriver $driver): FlowResult
    {
        $response = $driver->createCheckoutSession($ctx);

        // A hosted checkout ALWAYS completes via a browser redirect to the hosted
        // page — never a client-side SDK confirm — so stamp ActionType::Redirect
        // explicitly (a driver may build the action without a type).
        $action = $this->redirectAction($response->action());

        // While the redirect is pending the row stays Created (the "Created →
        // Redirect" lifecycle), NOT the driver's Processing mapping for an 'open'
        // session — Created is the only state from which every subsequent
        // transition is legal: → Processing (checkout.session.completed), →
        // Succeeded (payment_intent.succeeded), and → Expired
        // (checkout.session.expired). (Processing → Expired is ALSO legal as of
        // v2.5.0 for Tamara's post-approval 72h-expiry path, but the pre-redirect
        // row belongs at Created regardless.)
        $status = $action !== null
            ? PaymentStatus::Created
            : ($response->status() ?? PaymentStatus::Created);

        return new FlowResult(
            type: $action !== null ? FlowResultType::Redirect : $this->typeForStatus($status),
            status: $status,
            gatewayReference: $response->gatewayReference(),
            action: $action,
            raw: $response,
        );
    }

    public function advance(PaymentRecord $state, NormalizedEvent $event, GatewayDriver $driver): FlowResult
    {
        return new FlowResult(
            type: $this->typeForStatus($event->status),
            status: $event->status,
            gatewayReference: $event->gatewayReference !== '' ? $event->gatewayReference : $state->gatewayReference(),
            amountAuthorized: $event->amountAuthorized,
            amountCaptured: $event->amountCaptured,
            amountRefunded: $event->amountRefunded,
        );
    }

    /**
     * @return Capability[]
     */
    public function requiredCapabilities(): array
    {
        return [Capability::HostedCheckout];
    }

    public function describeParams(): ParamSchema
    {
        return ParamSchema::make()
            ->param('mode', 'string', ['payment', 'setup', 'subscription'], default: 'payment')
            ->param('success_url', 'string')
            ->param('cancel_url', 'string')
            ->param('product_name', 'string');
    }

    private function typeForStatus(PaymentStatus $status): FlowResultType
    {
        return match ($status) {
            PaymentStatus::Succeeded => FlowResultType::Completed,
            PaymentStatus::Failed, PaymentStatus::Expired => FlowResultType::Failed,
            default => FlowResultType::Pending,
        };
    }

    /**
     * Return the driver's redirect action stamped with ActionType::Redirect when
     * it lacks a type; a driver that already set one is preserved.
     */
    private function redirectAction(?RedirectAction $action): ?RedirectAction
    {
        if ($action === null || $action->type !== null) {
            return $action;
        }

        return new RedirectAction(
            url: $action->url,
            method: $action->method,
            parameters: $action->parameters,
            clientSecret: $action->clientSecret,
            type: ActionType::Redirect,
        );
    }
}
