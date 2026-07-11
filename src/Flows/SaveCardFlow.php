<?php

declare(strict_types=1);

namespace Gulf\Payments\Flows;

use Gulf\Payments\Contracts\DescribesParams;
use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\PaymentFlow;
use Gulf\Payments\Contracts\PaymentRecord;
use Gulf\Payments\Contracts\SupportsSetupIntents;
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
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * The "save card" strategy (v2.0.0 Wave 2 — Customers/Vault): tokenize a payment
 * method against a customer WITHOUT moving any money, via a Stripe SetupIntent.
 *
 * A $0 PaymentIntent is invalid on Stripe, so this flow calls the OPTIONAL
 * Contracts\SupportsSetupIntents::createSetupIntent side-interface (instanceof-
 * gated, the SupportsReturnConfirmation precedent) rather than createIntent. The
 * manager still persists a normal 'created' payments-ledger row BEFORE initiate()
 * (SPEC §5.4) — amount 0, flow='save_card', customer_reference=cus_, keyed on the
 * seti_ once created — because the state machine, the status endpoint, the
 * return-URL confirmation anchor and the DriverConformanceTest round-trip all key
 * off a payments row (a no-row design would need a parallel state machine, which
 * was rejected).
 *
 * ROW LIFECYCLE — traverses ONLY already-legal PaymentStateMachine::ALLOWED edges,
 * so this is NOT a state-machine addition and NOT a MAJOR flag:
 *   Created -> RequiresAction -> Succeeded   (3DS / SCA)
 *   Created -> Processing     -> Succeeded   (async confirm)
 *   Created -> Failed                        (setup_failed)
 * amount_captured stays 0 the whole way (no money moves); Succeeded means
 * "card saved", not "money charged" — which is why the integrate seam fires the
 * distinct Events\CardSaved (not PaymentSucceeded) so ->onSucceeded sugar is not
 * conflated with a real charge.
 *
 * advance() handles setup_intent.succeeded exactly like PaymentIntentFlow handles
 * payment_intent.succeeded and HARVESTS the setup_intent.payment_method (pm_) onto
 * the row's saved_payment_method column (mirroring RecurringFlow/DepositBalanceFlow)
 * so the saved card immediately feeds recurring/deposit_balance off-session charges.
 * The vault writeback (Services\VaultSync populating the card columns, closing the
 * v1 vault-null caveat) reads that harvested saved_payment_method downstream at the
 * integrate seam.
 */
final class SaveCardFlow implements DescribesParams, PaymentFlow
{
    public static function name(): string
    {
        return 'save_card';
    }

    public function describeParams(): ParamSchema
    {
        return ParamSchema::make()
            ->param('usage', 'string', ['off_session', 'on_session'], default: 'off_session')
            ->param('confirmation', 'string', ['automatic', 'manual'], default: 'automatic')
            ->param('sca', 'string', ['required', 'any'], default: 'required');
    }

    public function initiate(FlowContext $ctx, GatewayDriver $driver): FlowResult
    {
        // The frozen GatewayDriver contract has no setup-intent primitive; the
        // capability is validated at boot (requiredCapabilities()), but a driver
        // that declares SetupIntent yet does not implement the side-interface is a
        // driver-authoring bug — fail loudly rather than fatal on an undefined call.
        if (! $driver instanceof SupportsSetupIntents) {
            throw UnsupportedCapability::for(class_basename($driver), Capability::SetupIntent);
        }

        $response = $driver->createSetupIntent($ctx);

        return $this->resultFrom($response);
    }

    public function advance(PaymentRecord $state, NormalizedEvent $event, GatewayDriver $driver): FlowResult
    {
        // On setup_intent.succeeded (mapped to Succeeded by the mainline
        // StripeStatusMapper branch), harvest the saved pm_ onto the row so the
        // downstream vault writeback + the off-session charge flows can read it.
        if ($event->status === PaymentStatus::Succeeded) {
            $this->harvestSavedPaymentMethod($state, $event);
        }

        return new FlowResult(
            type: $this->typeForStatus($event->status),
            status: $event->status,
            gatewayReference: $event->gatewayReference !== '' ? $event->gatewayReference : $state->gatewayReference(),
            // amount_captured stays 0 — a save_card advance NEVER moves money.
        );
    }

    /**
     * @return Capability[]
     */
    public function requiredCapabilities(): array
    {
        // SetupIntent gates the flow itself; OffSession is required for the default
        // usage=off_session (the whole point of save_card is a card stored for later
        // off-session charging). requiredCapabilities() is validated at BOOT against
        // a param-less flow instance (ConfigValidator resolves app($class)), so it
        // cannot read the configured usage — the conservative default requires both,
        // which is correct for off_session and harmless for the rarer on_session
        // (that card is still charged off-session later).
        return [Capability::SetupIntent, Capability::OffSession];
    }

    /**
     * Fable change (3) — SOFT guard (no hard block): a save_card row is meant to
     * attach to a customer/owner, never to a billable subject (an Order). When the
     * just-persisted save_card row DOES carry a subject that already has monetary
     * (non-save_card, captured) payment rows, log a WARNING.
     *
     * This is exposed as a clean hook rather than run inside initiate() because a
     * flow's initiate() receives only a FlowContext, which by design carries no
     * subject; the integrate seam calls this from PaymentManager::executeBuilder
     * right after the save_card row persists (where the subject is known). It is
     * best-effort and never throws.
     */
    public function warnIfBillableSubject(PaymentRecord $record): void
    {
        if (! $record instanceof Model) {
            return;
        }

        $subjectType = $record->getAttribute('subject_type');
        $subjectId = $record->getAttribute('subject_id');

        if (! is_string($subjectType) || $subjectType === '' || $subjectId === null) {
            // No subject → the safe, intended shape (attached to a customer/owner).
            return;
        }

        $hasMonetarySibling = $record->newQuery()
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId)
            ->where('flow', '!=', self::name())
            ->where('amount_captured', '>', 0)
            ->exists();

        if ($hasMonetarySibling) {
            Log::warning(
                'payments: a save_card payment was attached to a billable subject that already carries monetary '.
                'payments. save_card should attach to a customer/owner, not an Order — do not ->for() an Order with '.
                'save_card.',
                ['payment' => $record->uuid(), 'subject_type' => $subjectType],
            );
        }
    }

    /**
     * Normalize a createSetupIntent GatewayResponse into a FlowResult, mapping the
     * SetupIntent status/next_action through the SAME RedirectAction path as
     * PaymentIntentFlow (ClientConfirm when a client secret is present, Redirect on
     * a redirect_to_url). No amount is ever projected — a save_card moves no money.
     */
    private function resultFrom(GatewayResponse $response): FlowResult
    {
        // A freshly created SetupIntent with no explicit status is still in the
        // 'created' family (requires_payment_method|requires_confirmation -> Created).
        $status = $response->status() ?? PaymentStatus::Created;
        $action = $this->stampActionType($response->action());

        $type = $action !== null
            ? ($this->isClientConfirm($action) ? FlowResultType::ClientAction : FlowResultType::Redirect)
            : $this->typeForStatus($status);

        return new FlowResult(
            type: $type,
            status: $status,
            gatewayReference: $response->gatewayReference(),
            action: $action,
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
     * Pull setup_intent.payment_method (pm_) out of the event's raw object and
     * stamp it onto the row's saved_payment_method when currently null (never
     * overwrite). Also stamps the customer_reference when present and null, so a
     * save_card confirmed by webhook feeds the later off-session charge flows.
     * Both fields may be a bare id string or an expanded ['id' => ...] object.
     */
    private function harvestSavedPaymentMethod(PaymentRecord $state, NormalizedEvent $event): void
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
