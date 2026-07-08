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
 * The "deposit now, charge the balance later" strategy (ADDENDUM §2.3).
 *
 * initiate() charges the DEPOSIT now via createIntent with setup_future_usage
 * off_session so the payment method is saved for the later balance charge. On
 * success the row is Succeeded (amount_captured = deposit). The manager already
 * stamps balance_due / balance_due_at from the builder; it also reads the saved
 * payment-method reference out of this result's raw GatewayResponse
 * (raw 'payment_method') and records it via PaymentRecord::setSavedPaymentMethod().
 *
 * advance() is n/a for the deposit itself. Balance settlement is a manager
 * operation (PaymentManager::settleBalance) — an off-session charge of the
 * balance_due against the saved PM that emits PaymentBalanceCharged.
 */
final class DepositBalanceFlow implements DescribesParams, PaymentFlow
{
    public function describeParams(): ParamSchema
    {
        return ParamSchema::make()
            ->param('deposit', 'string', ['immediate'], default: 'immediate')
            ->param('balance', 'string', ['deferred'], default: 'deferred')
            ->param('settle', 'string', ['action', 'time'], default: 'action')
            ->param('off_session', 'bool', default: true);
    }

    /**
     * The off-session flag is signalled to the driver both through
     * FlowContext::$offSession and via gatewayOptions for drivers that read the
     * raw option bag directly.
     */
    public function initiate(FlowContext $ctx, GatewayDriver $driver): FlowResult
    {
        // Signal off-session save so the driver stores the PM for the later
        // balance charge. The FlowContext is immutable, so hand the driver a
        // context carrying setup_future_usage in its gatewayOptions.
        $depositCtx = new FlowContext(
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

        $response = $driver->createIntent($depositCtx);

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
        // Real Stripe deposits confirm client-side, so the saved payment method +
        // owning customer only arrive on the async payment_intent.succeeded event
        // (not the synchronous initiate() response). When the deposit reaches
        // Succeeded, harvest them from the event's raw PI object and stamp them on
        // the row — but only when currently null (never overwrite an existing PM).
        // The transitioner saves $state after advance() (applyEventResult), so the
        // stamp persists and a later settleBalance() can charge off-session.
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
     * Pull payment_method + customer out of the event's raw PI object
     * ($event->raw['data']['object']) and stamp them on the record when found and
     * currently null. Both may be a bare id string or an expanded object array
     * (take ['id'] when an array).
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
     * Normalize an expandable Stripe field (string id or expanded ['id' => ...]
     * object array) to its id string, or null when absent/unusable.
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

    public static function name(): string
    {
        return 'deposit_balance';
    }

    /**
     * @return Capability[]
     */
    public function requiredCapabilities(): array
    {
        return [Capability::CreateIntent, Capability::OffSession];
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
