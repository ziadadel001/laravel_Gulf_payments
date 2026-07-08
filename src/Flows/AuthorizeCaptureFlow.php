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
 * The "book now, pay later" strategy (ADDENDUM §2.2): authorize a hold now, then
 * capture it within the window or auto-void.
 *
 * initiate() authorizes (PaymentIntent capture_method=manual): the card is
 * authorized and funds held but the customer is NOT charged. The result is
 * Authorized / RequiresCapture with amount_authorized set. The manager already
 * stamps expires_at from the builder onto the row.
 *
 * The capture is a MANAGER OPERATION (PaymentManager::capture) — it calls the
 * driver's capture primitive and emits PaymentCaptured explicitly (so ->onCapture
 * sugar fires). The auto-void deadline is enforced by the ExpireHeldPayments job
 * (M4) via PaymentManager::void().
 */
final class AuthorizeCaptureFlow implements DescribesParams, PaymentFlow
{
    public static function name(): string
    {
        return 'authorize_capture';
    }

    public function describeParams(): ParamSchema
    {
        return ParamSchema::make()
            ->param('capture', 'string', ['manual', 'automatic'], default: 'manual')
            ->param('hold_for', 'string', default: '24h')
            ->param('on_expiry', 'string', ['void', 'capture'], default: 'void');
    }

    public function initiate(FlowContext $ctx, GatewayDriver $driver): FlowResult
    {
        $response = $driver->authorize($ctx);

        $status = $response->status() ?? PaymentStatus::RequiresCapture;
        $action = $this->stampActionType($response->action());

        $type = match (true) {
            $action !== null && $this->isClientConfirm($action) => FlowResultType::ClientAction,
            $action !== null => FlowResultType::Redirect,
            $status === PaymentStatus::Authorized || $status === PaymentStatus::RequiresCapture => FlowResultType::Pending,
            $status === PaymentStatus::Failed => FlowResultType::Failed,
            default => FlowResultType::Pending,
        };

        return new FlowResult(
            type: $type,
            status: $status,
            gatewayReference: $response->gatewayReference(),
            action: $action,
            amountAuthorized: $response->amountAuthorized() ?? $ctx->amount,
            raw: $response,
        );
    }

    public function advance(PaymentRecord $state, NormalizedEvent $event, GatewayDriver $driver): FlowResult
    {
        // amount_capturable_updated → RequiresCapture; canceled → Canceled/Expired;
        // captured funds → Succeeded. The event's normalized status carries this.
        $status = $event->status;

        $type = match ($status) {
            PaymentStatus::Succeeded => FlowResultType::Completed,
            PaymentStatus::Canceled, PaymentStatus::Expired => FlowResultType::Failed,
            PaymentStatus::Failed => FlowResultType::Failed,
            default => FlowResultType::Pending,
        };

        return new FlowResult(
            type: $type,
            status: $status,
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
        return [Capability::Authorize, Capability::Capture, Capability::Void];
    }

    /**
     * Stamp an explicit ActionType on a driver-built RedirectAction when it lacks
     * one: ClientConfirm when a client secret is present, Redirect otherwise.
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
     * fallback so nothing breaks for a driver that never set a type.
     */
    private function isClientConfirm(RedirectAction $action): bool
    {
        return $action->type === ActionType::ClientConfirm || $action->clientSecret !== null;
    }
}
