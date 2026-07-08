<?php

declare(strict_types=1);

namespace Gulf\Payments\Flows;

use Gulf\Payments\Contracts\DescribesParams;
use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\PaymentFlow;
use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\FlowResult;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\ParamSchema;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\ActionType;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\FlowResultType;
use Gulf\Payments\Enums\PaymentStatus;

/**
 * The "pay now" strategy (ADDENDUM §2.1): create a PaymentIntent and confirm.
 *
 * Sub-modes are a knob on this ONE flow, driven by params.confirmation:
 *  - 'automatic' → create + confirm in one call; a synchronous Succeeded result
 *    when the gateway settled inline (the customer paid) — otherwise the gateway
 *    hands back a RequiresAction/Processing state to complete client-side.
 *  - 'manual' | 'webhook' | 'poll' → create the intent and return the
 *    client_secret / next-action; the terminal state arrives later by webhook or
 *    poll and is applied through advance().
 *
 * The manager persists the 'created' ledger row BEFORE initiate() (SPEC §5.4);
 * initiate() performs the gateway call ONLY and normalizes it into a FlowResult.
 */
final class PaymentIntentFlow implements DescribesParams, PaymentFlow
{
    public static function name(): string
    {
        return 'payment_intent';
    }

    public function describeParams(): ParamSchema
    {
        return ParamSchema::make()
            ->param('capture', 'string', ['automatic', 'manual'], default: 'automatic')
            ->param('confirmation', 'string', ['automatic', 'manual', 'webhook', 'poll'], default: 'automatic')
            ->param('sca', 'string', ['required', 'any'], default: 'required');
    }

    public function initiate(FlowContext $ctx, GatewayDriver $driver): FlowResult
    {
        $response = $driver->createIntent($ctx);

        return $this->resultFrom($response, $ctx);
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
        return [Capability::CreateIntent];
    }

    /**
     * Normalize a createIntent GatewayResponse into a FlowResult, mapping the
     * normalized status to a FlowResultType (Redirect/ClientAction when a
     * next-action is present, Completed on Succeeded, Failed on a decline,
     * Pending otherwise).
     */
    private function resultFrom(GatewayResponse $response, FlowContext $ctx): FlowResult
    {
        $status = $response->status() ?? PaymentStatus::Processing;
        $action = $this->stampActionType($response->action());

        $type = $action !== null
            ? ($this->isClientConfirm($action) ? FlowResultType::ClientAction : FlowResultType::Redirect)
            : $this->typeForStatus($status);

        return new FlowResult(
            type: $type,
            status: $status,
            gatewayReference: $response->gatewayReference(),
            action: $action,
            amountAuthorized: $response->amountAuthorized(),
            amountCaptured: $response->amountCaptured() ?? ($status === PaymentStatus::Succeeded ? $ctx->amount : null),
            amountRefunded: $response->amountRefunded(),
            raw: $response,
        );
    }

    private function typeForStatus(PaymentStatus $status): FlowResultType
    {
        return match ($status) {
            PaymentStatus::Succeeded => FlowResultType::Completed,
            PaymentStatus::Failed => FlowResultType::Failed,
            PaymentStatus::RequiresAction => FlowResultType::ClientAction,
            default => FlowResultType::Pending,
        };
    }

    /**
     * Stamp an explicit ActionType on a driver-built RedirectAction when it lacks
     * one: ClientConfirm when a client secret is present, Redirect otherwise. A
     * driver that already set a type is preserved. All other fields pass through.
     */
    private function stampActionType(?RedirectAction $action): ?RedirectAction
    {
        if ($action === null || $action->type !== null) {
            return $action;
        }

        return new RedirectAction(
            url: $action->url,
            method: $action->method,
            parameters: $action->parameters,
            clientSecret: $action->clientSecret,
            type: $action->clientSecret !== null ? ActionType::ClientConfirm : ActionType::Redirect,
        );
    }

    /**
     * Prefer the explicit ActionType::ClientConfirm; keep the clientSecret !== null
     * fallback so a driver that never set a type still behaves as before.
     */
    private function isClientConfirm(RedirectAction $action): bool
    {
        return $action->type === ActionType::ClientConfirm || $action->clientSecret !== null;
    }
}
