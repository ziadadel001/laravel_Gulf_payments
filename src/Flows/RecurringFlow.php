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
 * The "recurring" strategy (Fable roadmap): the first charge of a subscription.
 *
 * initiate() charges the FIRST period now via createIntent with setup_future_usage
 * off_session, reusing the proven deposit_balance off-session precedent, so the
 * payment method is saved for every later renewal. The manager records the saved
 * PM/customer from the result's raw GatewayResponse (raw 'payment_method' +
 * 'customer') and — when the 'subscriptions' module is installed and the builder
 * called ->recurEvery($period) — creates the payment_subscriptions schedule row
 * anchored to this payment.
 *
 * Later renewals are a MANAGER operation, PaymentManager::chargeSubscription():
 * an off-session charge on the saved PM, a normal payments row parented to this
 * anchor, with a deterministic idempotency key so a concurrent/retried renewal
 * cannot double-charge, and a dunning ladder on decline.
 *
 * advance() mirrors DepositBalanceFlow: a real Stripe first charge confirms
 * client-side, so the saved PM/customer arrive only on the async
 * payment_intent.succeeded event — harvest them from the raw PI object and stamp
 * the row (only when currently null) so the later off-session renewals can charge.
 */
final class RecurringFlow implements DescribesParams, PaymentFlow
{
    public static function name(): string
    {
        return 'recurring';
    }

    public function initiate(FlowContext $ctx, GatewayDriver $driver): FlowResult
    {
        // Signal off-session save so the driver stores the PM for later renewals
        // (the FlowContext is immutable — hand the driver one carrying
        // setup_future_usage in its gatewayOptions, mirroring DepositBalanceFlow).
        $firstChargeCtx = new FlowContext(
            amount: $ctx->amount,
            idempotencyKey: $ctx->idempotencyKey,
            params: $ctx->params,
            customer: $ctx->customer,
            paymentMethod: $ctx->paymentMethod,
            returnUrl: $ctx->returnUrl,
            cancelUrl: $ctx->cancelUrl,
            tenantId: $ctx->tenantId,
            metadata: $ctx->metadata,
            gatewayOptions: $ctx->gatewayOptions + ['setup_future_usage' => 'off_session'],
            expiresAt: $ctx->expiresAt,
            balance: $ctx->balance,
            balanceDueAt: $ctx->balanceDueAt,
            offSession: $ctx->offSession ?? true,
        );

        $response = $driver->createIntent($firstChargeCtx);

        $status = $response->status() ?? PaymentStatus::Processing;
        $action = $this->stampActionType($response->action());

        $type = match (true) {
            $action !== null && $this->isClientConfirm($action) => FlowResultType::ClientAction,
            $action !== null => FlowResultType::Redirect,
            $status === PaymentStatus::Succeeded => FlowResultType::Completed,
            $status === PaymentStatus::Failed => FlowResultType::Failed,
            default => FlowResultType::Pending,
        };

        return new FlowResult(
            type: $type,
            status: $status,
            gatewayReference: $response->gatewayReference(),
            action: $action,
            amountCaptured: $response->amountCaptured() ?? ($status === PaymentStatus::Succeeded ? $ctx->amount : null),
            raw: $response,
        );
    }

    public function advance(PaymentRecord $state, NormalizedEvent $event, GatewayDriver $driver): FlowResult
    {
        if ($event->status === PaymentStatus::Succeeded) {
            $this->stampSavedPaymentMethod($state, $event);
        }

        return new FlowResult(
            type: $event->status === PaymentStatus::Succeeded ? FlowResultType::Completed : FlowResultType::Pending,
            status: $event->status,
            gatewayReference: $event->gatewayReference !== '' ? $event->gatewayReference : $state->gatewayReference(),
            amountCaptured: $event->amountCaptured,
            amountRefunded: $event->amountRefunded,
        );
    }

    /**
     * @return Capability[]
     */
    public function requiredCapabilities(): array
    {
        return [Capability::CreateIntent, Capability::OffSession];
    }

    public function describeParams(): ParamSchema
    {
        return ParamSchema::make()
            ->param('capture', 'string', ['automatic'], default: 'automatic')
            ->param('confirmation', 'string', ['automatic', 'manual', 'webhook', 'poll'], default: 'automatic')
            ->param('off_session', 'bool', default: true);
    }

    /**
     * Pull payment_method + customer out of the event's raw PI object and stamp
     * them on the record when found and currently null (never overwrite). Both may
     * be a bare id string or an expanded object array (take ['id'] when an array).
     */
    private function stampSavedPaymentMethod(PaymentRecord $state, NormalizedEvent $event): void
    {
        $object = $event->raw['data']['object'] ?? null;

        if (! is_array($object)) {
            return;
        }

        if ($state->savedPaymentMethod() === null) {
            $pm = $this->extractId($object['payment_method'] ?? null);
            if ($pm !== null) {
                $state->setSavedPaymentMethod($pm);
            }
        }

        if ($state->customerReference() === null) {
            $customer = $this->extractId($object['customer'] ?? null);
            if ($customer !== null) {
                $state->setCustomerReference($customer);
            }
        }
    }

    /**
     * Normalize an expandable field (string id or expanded ['id' => ...] object
     * array) to its id string, or null when absent/unusable.
     */
    private function extractId(mixed $value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        if (is_array($value) && isset($value['id']) && is_string($value['id']) && $value['id'] !== '') {
            return $value['id'];
        }

        return null;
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
