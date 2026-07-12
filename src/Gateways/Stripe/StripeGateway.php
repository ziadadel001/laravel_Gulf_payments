<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Stripe;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\ManagesCustomers;
use Gulf\Payments\Contracts\SupportsConnectedAccounts;
use Gulf\Payments\Contracts\SupportsConnectedAccountScoping;
use Gulf\Payments\Contracts\SupportsPayouts;
use Gulf\Payments\Contracts\SupportsRefundManagement;
use Gulf\Payments\Contracts\SupportsSetupIntents;
use Gulf\Payments\Contracts\SupportsTransfers;
use Gulf\Payments\Data\AccountLink;
use Gulf\Payments\Data\AccountLinkRequest;
use Gulf\Payments\Data\Address;
use Gulf\Payments\Data\ApplicationFeeQuery;
use Gulf\Payments\Data\ConnectAccountQuery;
use Gulf\Payments\Data\ConnectAccountRequest;
use Gulf\Payments\Data\ConnectAccountUpdate;
use Gulf\Payments\Data\CustomerProfile;
use Gulf\Payments\Data\CustomerResult;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\PaymentMethodResult;
use Gulf\Payments\Data\PayoutQuery;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Data\RefundDetail;
use Gulf\Payments\Data\RefundQuery;
use Gulf\Payments\Data\RefundRequest;
use Gulf\Payments\Data\TransferQuery;
use Gulf\Payments\Data\TransferRequest;
use Gulf\Payments\Enums\AccountLinkType;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\ChargeModel;
use Gulf\Payments\Enums\RefundReason;
use Gulf\Payments\Enums\RefundStatus;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\GatewaySdkMissing;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Stripe\Account as StripeAccount;
use Stripe\AccountLink as StripeAccountLink;
use Stripe\ApplicationFee as StripeApplicationFee;
use Stripe\ApplicationFeeRefund as StripeApplicationFeeRefund;
use Stripe\Checkout\Session as CheckoutSession;
use Stripe\Customer as StripeCustomer;
use Stripe\Exception\ApiErrorException;
use Stripe\PaymentIntent;
use Stripe\PaymentMethod as StripePaymentMethod;
use Stripe\Payout as StripePayout;
use Stripe\Refund;
use Stripe\SetupIntent;
use Stripe\StripeClient;
use Stripe\StripeObject;
use Stripe\Transfer as StripeTransfer;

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
final class StripeGateway implements GatewayDriver, ManagesCustomers, SupportsConnectedAccounts, SupportsConnectedAccountScoping, SupportsPayouts, SupportsRefundManagement, SupportsSetupIntents, SupportsTransfers
{
    /**
     * The pinned Stripe API version. Unpinned packages break silently when
     * Stripe rotates an account default; this constant is the single pin, and is
     * env-overridable through StripeConfig::$apiVersion.
     */
    public const API_VERSION = '2025-08-27.basil';

    /**
     * v2.0.0 Wave 4.1 (Ruling A): the ONE-SHOT connected-account scope armed by
     * forConnectedAccount() and CONSUMED (then reset to null) by the NEXT
     * capture / void / refund / retrieve. Null on the byte-identical no-connect
     * path — a DIRECT-charge follow-up sets it to the persisted "acct_..." so the
     * op replays the Stripe-Account header on the platform api_key.
     */
    private ?string $pendingConnectedAccount = null;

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

    /**
     * v2.0.0 Wave 4.1 (Ruling A) — arm the ONE-SHOT connected-account scope the
     * NEXT capture / void / refund / retrieve consumes then clears. Callers pass
     * null on the no-connect / platform path to explicitly clear any residue, so a
     * singleton driver instance can never strand a prior charge's scope.
     */
    public function forConnectedAccount(?string $connectedAccountId): void
    {
        $this->pendingConnectedAccount = $connectedAccountId;
    }

    public function createIntent(FlowContext $ctx): GatewayResponse
    {
        try {
            $params = $this->paymentIntentParams($ctx);
            $opts = $this->requestOptions($ctx->idempotencyKey);

            // v2.0.0 Wave 4 (Connect charge models): the connect params ride ONLY
            // inside this branch, so the no-connect path (connect === null) emits
            // byte-identical params + idempotency key.
            if ($ctx->connect !== null) {
                [$params, $opts] = $this->applyConnect($params, $ctx);
            }

            $intent = $this->stripe->paymentIntents->create($params, $opts);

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
            $opts = $this->requestOptions($ctx->idempotencyKey);

            // v2.0.0 Wave 4 (Connect charge models): additive connect branch — the
            // no-connect path (connect === null) stays byte-identical.
            if ($ctx->connect !== null) {
                [$params, $opts] = $this->applyConnect($params, $ctx);
            }

            $intent = $this->stripe->paymentIntents->create($params, $opts);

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
        // Wave 4.1 (Ruling A): consume the one-shot connected-account scope into a
        // local and RESET it in the finally, so an exception cannot strand stale
        // scope onto the next (possibly unrelated) op. The deterministic key gains
        // the acct dimension ONLY when scoped; the null-scope key stays
        // BYTE-IDENTICAL to the pre-Wave-4.1 code path.
        $acct = $this->pendingConnectedAccount;

        try {
            $params = [];
            if ($amount !== null) {
                $params['amount_to_capture'] = $amount->minorUnits();
            }

            $key = $acct !== null
                ? 'cap:'.$acct.':'.$gatewayReference.':'.($amount?->minorUnits() ?? 'full')
                : 'cap:'.$gatewayReference.':'.($amount?->minorUnits() ?? 'full');

            $intent = $this->stripe->paymentIntents->capture(
                $gatewayReference,
                $params,
                $this->requestOptions($key, $acct),
            );

            return $this->wrapPaymentIntent($intent);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        } finally {
            $this->pendingConnectedAccount = null;
        }
    }

    /**
     * A retried void carries a deterministic idempotency key so a concurrent
     * duplicate cancel is deduped by Stripe rather than double-acting.
     */
    public function void(string $gatewayReference): GatewayResponse
    {
        // Wave 4.1 (Ruling A): consume+reset the one-shot scope (see capture()).
        $acct = $this->pendingConnectedAccount;

        try {
            $key = $acct !== null
                ? 'void:'.$acct.':'.$gatewayReference
                : 'void:'.$gatewayReference;

            $intent = $this->stripe->paymentIntents->cancel(
                $gatewayReference,
                [],
                $this->requestOptions($key, $acct),
            );

            return $this->wrapPaymentIntent($intent);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        } finally {
            $this->pendingConnectedAccount = null;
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
        // Wave 4.1 (Ruling A): consume+reset the one-shot scope (see capture()).
        $acct = $this->pendingConnectedAccount;

        try {
            $params = ['payment_intent' => $gatewayReference];
            if ($amount !== null) {
                $params['amount'] = $amount->minorUnits();
            }
            if ($reason !== null) {
                $params['reason'] = $reason;
            }

            $key = $acct !== null
                ? 'refund:'.$acct.':'.$gatewayReference.':'.($amount?->minorUnits() ?? 'full').':'.($reason ?? '')
                : 'refund:'.$gatewayReference.':'.($amount?->minorUnits() ?? 'full').':'.($reason ?? '');

            $refund = $this->stripe->refunds->create($params, $this->requestOptions($key, $acct));

            return $this->wrapRefund($refund);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        } finally {
            $this->pendingConnectedAccount = null;
        }
    }

    // --- v2.0.0 Wave 1: the enriched refund surface (SupportsRefundManagement) ---
    // These sit BESIDE the frozen refund() primitive above (which is byte-identical
    // and keeps its documented same-amount limitation). Each maps to a
    // StripeClient refunds->* call; the row-first uuid7 is forwarded verbatim as
    // idempotency_key, and $accountId (dormant in Wave 1, Edge 2 supplies it) rides
    // as the Stripe-Account header for a DIRECT-charge refund.

    public function createRefund(RefundRequest $request): RefundDetail
    {
        if (! $this->supports(Capability::RefundManagement)) {
            throw UnsupportedCapability::for($this->name(), Capability::RefundManagement);
        }

        try {
            $params = array_filter([
                'payment_intent' => $request->paymentIntentReference,
                'charge' => $request->chargeReference,
                'amount' => $request->amount?->minorUnits(),
                'reason' => $request->reason?->value,
                'refund_application_fee' => $request->refundApplicationFee ? true : null,
                'reverse_transfer' => $request->reverseTransfer ? true : null,
                'metadata' => $request->metadata !== [] ? $request->metadata : null,
            ], static fn (mixed $value): bool => $value !== null);

            $opts = $this->requestOptions($request->idempotencyKey);
            if ($request->accountId !== null) {
                $opts['stripe_account'] = $request->accountId;
            }

            $refund = $this->stripe->refunds->create($params, $opts);

            return $this->wrapRefundDetail($refund, $request->accountId);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function retrieveRefund(string $refundReference, ?string $accountId = null): RefundDetail
    {
        try {
            $refund = $this->stripe->refunds->retrieve(
                $refundReference,
                [],
                $accountId !== null ? ['stripe_account' => $accountId] : [],
            );

            return $this->wrapRefundDetail($refund, $accountId);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function cancelRefund(string $refundReference, ?string $accountId = null): RefundDetail
    {
        try {
            $refund = $this->stripe->refunds->cancel(
                $refundReference,
                [],
                $accountId !== null ? ['stripe_account' => $accountId] : [],
            );

            return $this->wrapRefundDetail($refund, $accountId);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function listRefunds(RefundQuery $query): array
    {
        try {
            $params = array_filter([
                'charge' => $query->chargeReference,
                'payment_intent' => $query->paymentIntentReference,
                'limit' => $query->limit,
            ], static fn (mixed $value): bool => $value !== null);

            $collection = $this->stripe->refunds->all(
                $params,
                $query->accountId !== null ? ['stripe_account' => $query->accountId] : [],
            );

            $details = [];
            foreach ($collection->data as $refund) {
                if ($refund instanceof Refund) {
                    $details[] = $this->wrapRefundDetail($refund, $query->accountId);
                }
            }

            return $details;
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    // --- v2.0.0 Wave 2: the customer surface (ManagesCustomers) ---------------
    // These sit BESIDE the frozen GatewayDriver primitives (which stay byte-
    // identical). PLATFORM-ONLY in v2.0.0: a non-null $connectedAccountId on any
    // op is REJECTED (guardPlatformOnly) — Connect-customer support is deferred to
    // v2.1. Each op catches ApiErrorException -> StripeErrorMapper (unchanged).

    public function createCustomer(CustomerProfile $profile, ?string $connectedAccountId = null): CustomerResult
    {
        $this->guardCustomerOp($connectedAccountId);

        try {
            $customer = $this->stripe->customers->create(
                $this->customerParams($profile),
                $this->requestOptions($this->profileIdempotencyKey($profile)),
            );

            return $this->wrapCustomer($customer);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function retrieveCustomer(string $customerReference, ?string $connectedAccountId = null): CustomerResult
    {
        $this->guardCustomerOp($connectedAccountId);

        try {
            $customer = $this->stripe->customers->retrieve($customerReference, []);

            return $this->wrapCustomer($customer);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function updateCustomer(string $customerReference, CustomerProfile $profile, ?string $connectedAccountId = null): CustomerResult
    {
        $this->guardCustomerOp($connectedAccountId);

        try {
            $customer = $this->stripe->customers->update(
                $customerReference,
                $this->customerParams($profile),
                $this->requestOptions($this->profileIdempotencyKey($profile)),
            );

            return $this->wrapCustomer($customer);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function deleteCustomer(string $customerReference, ?string $connectedAccountId = null): CustomerResult
    {
        $this->guardCustomerOp($connectedAccountId);

        try {
            $customer = $this->stripe->customers->delete($customerReference, []);

            return $this->wrapCustomer($customer);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function listCustomers(array $filters, ?string $startingAfter = null, int $limit = 20, ?string $connectedAccountId = null): array
    {
        $this->guardCustomerOp($connectedAccountId);

        try {
            $params = array_filter([
                'limit' => $limit,
                'email' => is_string($filters['email'] ?? null) ? $filters['email'] : null,
                'starting_after' => $startingAfter,
            ], static fn (mixed $value): bool => $value !== null);

            $collection = $this->stripe->customers->all($params);

            $data = [];
            foreach ($collection->data as $customer) {
                if ($customer instanceof StripeCustomer) {
                    $data[] = $this->wrapCustomer($customer);
                }
            }

            return ['data' => $data, 'hasMore' => (bool) ($collection->has_more ?? false)];
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function searchCustomers(string $query, ?string $page = null, int $limit = 20, ?string $connectedAccountId = null): array
    {
        $this->guardCustomerOp($connectedAccountId);

        try {
            $params = array_filter([
                'query' => $query,
                'limit' => $limit,
                'page' => $page,
            ], static fn (mixed $value): bool => $value !== null);

            $result = $this->stripe->customers->search($params);

            $data = [];
            foreach ($result->data as $customer) {
                if ($customer instanceof StripeCustomer) {
                    $data[] = $this->wrapCustomer($customer);
                }
            }

            $nextPage = is_string($result->next_page ?? null) ? $result->next_page : null;

            return ['data' => $data, 'nextPage' => $nextPage];
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function attachPaymentMethod(string $customerReference, string $paymentMethodReference, ?string $connectedAccountId = null): PaymentMethodResult
    {
        $this->guardCustomerOp($connectedAccountId);

        try {
            $pm = $this->stripe->paymentMethods->attach(
                $paymentMethodReference,
                ['customer' => $customerReference],
            );

            return $this->wrapPaymentMethod($pm);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function detachPaymentMethod(string $paymentMethodReference, ?string $connectedAccountId = null): PaymentMethodResult
    {
        $this->guardCustomerOp($connectedAccountId);

        try {
            $pm = $this->stripe->paymentMethods->detach($paymentMethodReference, []);

            return $this->wrapPaymentMethod($pm);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function listPaymentMethods(string $customerReference, ?string $type = 'card', ?string $connectedAccountId = null): array
    {
        $this->guardCustomerOp($connectedAccountId);

        try {
            $collection = $this->stripe->paymentMethods->all(array_filter([
                'customer' => $customerReference,
                'type' => $type,
            ], static fn (mixed $value): bool => $value !== null));

            $results = [];
            foreach ($collection->data as $pm) {
                if ($pm instanceof StripePaymentMethod) {
                    $results[] = $this->wrapPaymentMethod($pm);
                }
            }

            return $results;
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function retrievePaymentMethod(string $paymentMethodReference, ?string $connectedAccountId = null): PaymentMethodResult
    {
        $this->guardCustomerOp($connectedAccountId);

        try {
            $pm = $this->stripe->paymentMethods->retrieve($paymentMethodReference, []);

            return $this->wrapPaymentMethod($pm);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function setDefaultPaymentMethod(string $customerReference, string $paymentMethodReference, ?string $connectedAccountId = null): CustomerResult
    {
        $this->guardCustomerOp($connectedAccountId);

        try {
            // Stripe's ONLY durable default is invoice_settings.default_payment_method.
            $customer = $this->stripe->customers->update(
                $customerReference,
                ['invoice_settings' => ['default_payment_method' => $paymentMethodReference]],
            );

            return $this->wrapCustomer($customer);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    // --- v2.0.0 Wave 2: SetupIntents (SupportsSetupIntents) -------------------
    // createSetupIntent mirrors createIntent (RedirectAction-driven client-confirm
    // / redirect), but moves NO money — it powers the save_card flow. The seti_ is
    // the reference the save_card row is keyed on.

    public function createSetupIntent(FlowContext $context): GatewayResponse
    {
        if (! $this->supports(Capability::SetupIntent)) {
            throw UnsupportedCapability::for($this->name(), Capability::SetupIntent);
        }

        try {
            $seti = $this->stripe->setupIntents->create(
                $this->setupIntentParams($context),
                $this->requestOptions($context->idempotencyKey),
            );

            return $this->wrapSetupIntent($seti);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function confirmSetupIntent(string $setupIntentReference, ?string $paymentMethod = null): GatewayResponse
    {
        try {
            $params = $paymentMethod !== null ? ['payment_method' => $paymentMethod] : [];
            $key = 'seti_confirm:'.$setupIntentReference.':'.($paymentMethod ?? '');

            $seti = $this->stripe->setupIntents->confirm(
                $setupIntentReference,
                $params,
                $this->requestOptions($key),
            );

            return $this->wrapSetupIntent($seti);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function retrieveSetupIntent(string $setupIntentReference): GatewayResponse
    {
        try {
            $seti = $this->stripe->setupIntents->retrieve(
                $setupIntentReference,
                ['expand' => ['payment_method']],
            );

            return $this->wrapSetupIntent($seti);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function retrieve(string $gatewayReference): GatewayResponse
    {
        // Wave 4.1 (Ruling A): consume+reset the one-shot scope (see capture()).
        // retrieve carries no idempotency key, so the acct rides ONLY as the
        // Stripe-Account header; the null-scope call passes an empty opts array
        // (no header) — behavior-identical to the pre-Wave-4.1 two-arg call.
        $acct = $this->pendingConnectedAccount;

        try {
            $intent = $this->stripe->paymentIntents->retrieve(
                $gatewayReference,
                ['expand' => ['latest_charge.balance_transaction']],
                $acct !== null && $acct !== '' ? ['stripe_account' => $acct] : [],
            );

            return $this->wrapPaymentIntent($intent);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        } finally {
            $this->pendingConnectedAccount = null;
        }
    }

    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        return (new StripeWebhookParser($this->config, $this->status))->parse($payload, $headers);
    }

    // --- v2.0.0 Wave 3: connected accounts (SupportsConnectedAccounts) ---------
    // These sit BESIDE the frozen GatewayDriver primitives (which stay byte-
    // identical). PLATFORM-KEY in Wave 3: every account op is issued with the
    // platform key and NO Stripe-Account header (charge-model / on-behalf-of
    // scoping is Wave 4). Each op catches ApiErrorException -> StripeErrorMapper.

    public function createAccount(ConnectAccountRequest $request): GatewayResponse
    {
        $this->requireConnectedAccounts();

        try {
            $account = $this->stripe->accounts->create($this->accountCreateParams($request));

            return $this->wrapAccount($account);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function retrieveAccount(string $accountReference): GatewayResponse
    {
        $this->requireConnectedAccounts();

        try {
            return $this->wrapAccount($this->stripe->accounts->retrieve($accountReference));
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function updateAccount(string $accountReference, ConnectAccountUpdate $update): GatewayResponse
    {
        $this->requireConnectedAccounts();

        try {
            $account = $this->stripe->accounts->update($accountReference, $this->accountUpdateParams($update));

            return $this->wrapAccount($account);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function deleteAccount(string $accountReference): GatewayResponse
    {
        $this->requireConnectedAccounts();

        try {
            return $this->wrapAccount($this->stripe->accounts->delete($accountReference));
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function rejectAccount(string $accountReference, string $reason): GatewayResponse
    {
        $this->requireConnectedAccounts();

        try {
            return $this->wrapAccount($this->stripe->accounts->reject($accountReference, ['reason' => $reason]));
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function listAccounts(ConnectAccountQuery $query): GatewayResponse
    {
        $this->requireConnectedAccounts();

        try {
            $params = array_filter([
                'limit' => $query->limit,
                'starting_after' => $query->startingAfter,
            ], static fn (mixed $value): bool => $value !== null);

            $collection = $this->stripe->accounts->all($params);

            $data = [];
            foreach ($collection->data as $account) {
                if ($account instanceof StripeAccount) {
                    $data[] = $account->toArray();
                }
            }

            return new GatewayResponse(raw: ['data' => $data, 'has_more' => (bool) ($collection->has_more ?? false)]);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function createAccountLink(AccountLinkRequest $request): AccountLink
    {
        $this->requireConnectedAccounts();

        try {
            $link = $this->stripe->accountLinks->create(array_filter([
                'account' => $request->accountReference,
                'refresh_url' => $request->refreshUrl,
                'return_url' => $request->returnUrl,
                'type' => $request->type->value,
            ], static fn (mixed $value): bool => $value !== null && $value !== ''));

            return $this->wrapAccountLink($link, $request->type);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function createLoginLink(string $accountReference): AccountLink
    {
        $this->requireConnectedAccounts();

        try {
            $link = $this->stripe->accounts->createLoginLink($accountReference);

            // A login link (Express dashboard) carries no expiry and no
            // onboarding/update semantics; AccountOnboarding is the nominal type.
            return new AccountLink(
                url: is_string($link->url ?? null) ? $link->url : '',
                expiresAt: null,
                type: AccountLinkType::AccountOnboarding,
            );
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function parseConnectWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        return (new StripeWebhookParser($this->config, $this->status))->parseConnect($payload, $headers);
    }

    // --- v2.0.0 Wave 5: transfers (SupportsTransfers) -------------------------
    // Money movement PLATFORM -> connected account. Every transfer op is issued
    // with the PLATFORM key and NO Stripe-Account header (the transfer's
    // `destination` addresses the connected account instead). Each op catches
    // ApiErrorException -> StripeErrorMapper. The lossless envelope carries the
    // untouched Stripe Transfer object; the ConnectManager re-projects it and
    // TransferSync upserts the payment_transfers row.

    public function createTransfer(TransferRequest $request): GatewayResponse
    {
        $this->requireTransfers();

        try {
            $params = array_filter([
                'amount' => $request->amount->minorUnits(),
                'currency' => strtolower($request->currency),
                'destination' => $request->destinationAccount,
                'source_transaction' => $request->sourceTransaction,
                'transfer_group' => $request->transferGroup,
                'metadata' => $request->metadata !== [] ? $request->metadata : null,
            ], static fn (mixed $value): bool => $value !== null);

            // A retried/concurrent transfer of the SAME amount to the SAME
            // destination (+group) shares a DETERMINISTIC key so Stripe dedupes
            // the second call rather than double-moving real money (SPEC §4.5).
            // Mirrors the frozen cap:/void:/refund: precedent. Transfers are
            // platform-scoped, so no Stripe-Account header rides.
            $key = 'transfer:'.$request->destinationAccount.':'.$request->amount->minorUnits().':'.($request->transferGroup ?? '');

            return $this->wrapTransfer($this->stripe->transfers->create($params, $this->requestOptions($key)));
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function reverseTransfer(string $transferRef, ?Money $amount = null): GatewayResponse
    {
        $this->requireTransfers();

        try {
            $params = [];
            if ($amount !== null) {
                $params['amount'] = $amount->minorUnits();
            }

            // Create the reversal (trr_), then RE-READ the parent transfer so the
            // returned envelope carries the UPDATED amount_reversed — the reversal
            // object itself does not, and TransferSync derives the reversal DELTA +
            // the TransferReversed amount from the transfer's cumulative
            // amount_reversed. A transfer is platform-scoped, so no header rides.
            //
            // The reversal carries a DETERMINISTIC idempotency key (ref + amount)
            // so a retried reversal is deduped by Stripe rather than double-
            // reversing (SPEC §4.5); the re-read retrieve needs none.
            $key = 'reverse:'.$transferRef.':'.($amount?->minorUnits() ?? 'full');

            $this->stripe->transfers->createReversal($transferRef, $params, $this->requestOptions($key));

            return $this->wrapTransfer($this->stripe->transfers->retrieve($transferRef, []));
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function retrieveTransfer(string $transferRef): GatewayResponse
    {
        $this->requireTransfers();

        try {
            return $this->wrapTransfer($this->stripe->transfers->retrieve($transferRef, []));
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function listTransfers(TransferQuery $query): GatewayResponse
    {
        $this->requireTransfers();

        try {
            $params = array_filter([
                'destination' => $query->destinationAccount,
                'transfer_group' => $query->transferGroup,
                'limit' => $query->limit,
                'starting_after' => $query->startingAfter,
            ], static fn (mixed $value): bool => $value !== null);

            $collection = $this->stripe->transfers->all($params);

            $data = [];
            foreach ($collection->data as $transfer) {
                if ($transfer instanceof StripeTransfer) {
                    $data[] = $transfer->toArray();
                }
            }

            return new GatewayResponse(raw: ['data' => $data, 'has_more' => (bool) ($collection->has_more ?? false)]);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    // --- v2.0.0 Wave 5: payouts + application-fee refunds (SupportsPayouts) ----
    // A payout acts on a CONNECTED account, so it rides the Stripe-Account header on
    // the PLATFORM key (the "acct_..." reference as the header). The MONEY-MOVING ops
    // (createPayout, refundApplicationFee) ALSO carry a DETERMINISTIC idempotency key
    // so a retried/concurrent call is deduped by Stripe rather than double-paying;
    // the READ ops (list/retrieve) carry none (idempotency is irrelevant to a read).
    // Application-fee ops are PLATFORM-scoped (no header). Each op catches
    // ApiErrorException -> StripeErrorMapper.

    public function createPayout(string $connectedAccountRef, Money $amount): GatewayResponse
    {
        $this->requirePayouts();

        try {
            // A retried payout for the SAME amount on the SAME connected account
            // shares a DETERMINISTIC key so Stripe dedupes it rather than double-
            // paying out real money (SPEC §4.5). The key rides ALONGSIDE the
            // Stripe-Account header on the platform key.
            $key = 'payout:'.$connectedAccountRef.':'.$amount->minorUnits();

            $payout = $this->stripe->payouts->create(
                ['amount' => $amount->minorUnits(), 'currency' => strtolower($amount->currency())],
                $this->requestOptions($key, $connectedAccountRef),
            );

            return $this->wrapPayout($payout);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function listPayouts(string $connectedAccountRef, PayoutQuery $query): GatewayResponse
    {
        $this->requirePayouts();

        try {
            $params = array_filter([
                'limit' => $query->limit,
                'starting_after' => $query->startingAfter,
            ], static fn (mixed $value): bool => $value !== null);

            $collection = $this->stripe->payouts->all($params, $this->requestOptions('', $connectedAccountRef));

            $data = [];
            foreach ($collection->data as $payout) {
                if ($payout instanceof StripePayout) {
                    $data[] = $payout->toArray();
                }
            }

            return new GatewayResponse(raw: ['data' => $data, 'has_more' => (bool) ($collection->has_more ?? false)]);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function retrievePayout(string $connectedAccountRef, string $payoutRef): GatewayResponse
    {
        $this->requirePayouts();

        try {
            return $this->wrapPayout(
                $this->stripe->payouts->retrieve($payoutRef, [], $this->requestOptions('', $connectedAccountRef)),
            );
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function refundApplicationFee(string $applicationFeeRef, ?Money $amount = null): GatewayResponse
    {
        $this->requirePayouts();

        try {
            $params = [];
            if ($amount !== null) {
                $params['amount'] = $amount->minorUnits();
            }

            // A retried application-fee refund of the SAME amount on the SAME fee
            // shares a DETERMINISTIC key so Stripe dedupes it rather than double-
            // refunding (SPEC §4.5). PLATFORM-scoped (application fees live on the
            // platform) — NO Stripe-Account header.
            $key = 'appfeerefund:'.$applicationFeeRef.':'.($amount?->minorUnits() ?? 'full');

            $refund = $this->stripe->applicationFees->createRefund($applicationFeeRef, $params, $this->requestOptions($key));

            return $this->wrapApplicationFeeRefund($refund);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    public function listApplicationFees(ApplicationFeeQuery $query): GatewayResponse
    {
        $this->requirePayouts();

        try {
            $params = array_filter([
                'charge' => $query->charge,
                'limit' => $query->limit,
                'starting_after' => $query->startingAfter,
            ], static fn (mixed $value): bool => $value !== null);

            $collection = $this->stripe->applicationFees->all($params);

            $data = [];
            foreach ($collection->data as $fee) {
                if ($fee instanceof StripeApplicationFee) {
                    $data[] = $fee->toArray();
                }
            }

            return new GatewayResponse(raw: ['data' => $data, 'has_more' => (bool) ($collection->has_more ?? false)]);
        } catch (ApiErrorException $e) {
            throw $this->errors->map($e);
        }
    }

    /**
     * Gate a transfer op on Capability::Transfers (Stripe's supports() is
     * unconditionally true, so this never throws for Stripe but keeps the
     * interface contract explicit — the requireConnectedAccounts precedent).
     */
    private function requireTransfers(): void
    {
        if (! $this->supports(Capability::Transfers)) {
            throw UnsupportedCapability::for($this->name(), Capability::Transfers);
        }
    }

    /**
     * Gate a payout / application-fee-refund op on Capability::Payouts.
     */
    private function requirePayouts(): void
    {
        if (! $this->supports(Capability::Payouts)) {
            throw UnsupportedCapability::for($this->name(), Capability::Payouts);
        }
    }

    /**
     * Wrap a Stripe Transfer (create / reverse-then-reretrieve / retrieve / all
     * element) into the lossless GatewayResponse envelope keyed on the tr_ id.
     */
    private function wrapTransfer(StripeTransfer $transfer): GatewayResponse
    {
        return new GatewayResponse(
            gatewayReference: (string) $transfer->id,
            raw: $transfer->toArray(),
        );
    }

    /**
     * Wrap a Stripe Payout (create / retrieve / all element) into the lossless
     * GatewayResponse envelope keyed on the po_ id.
     */
    private function wrapPayout(StripePayout $payout): GatewayResponse
    {
        return new GatewayResponse(
            gatewayReference: (string) $payout->id,
            raw: $payout->toArray(),
        );
    }

    /**
     * Wrap a Stripe ApplicationFeeRefund (fr_) into the lossless GatewayResponse
     * envelope keyed on its fr_ id; the raw carries the parent application fee id
     * (`fee`) the ConnectManager re-projects into Data\ApplicationFeeRefund.
     */
    private function wrapApplicationFeeRefund(StripeApplicationFeeRefund $refund): GatewayResponse
    {
        return new GatewayResponse(
            gatewayReference: (string) $refund->id,
            raw: $refund->toArray(),
        );
    }

    /**
     * Gate a connected-account op on Capability::ConnectedAccounts (Stripe's
     * supports() is unconditionally true, so this never throws for Stripe but
     * keeps the interface contract explicit — the ManagesCustomers precedent).
     */
    private function requireConnectedAccounts(): void
    {
        if (! $this->supports(Capability::ConnectedAccounts)) {
            throw UnsupportedCapability::for($this->name(), Capability::ConnectedAccounts);
        }
    }

    /**
     * The Stripe accounts->create param shape from a ConnectAccountRequest. Each
     * requested capability maps to ['requested' => true]; country/email/metadata
     * are omitted when absent.
     *
     * @return array<string, mixed>
     */
    private function accountCreateParams(ConnectAccountRequest $request): array
    {
        return array_filter([
            'type' => $request->type->value,
            'country' => $request->country,
            'email' => $request->email,
            'capabilities' => $this->capabilityParams($request->requestedCapabilities),
            'metadata' => $request->metadata !== [] ? $request->metadata : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The Stripe accounts->update param shape from a ConnectAccountUpdate. Every
     * field is omitted when the caller left it null/empty (the account type is
     * immutable and never sent).
     *
     * @return array<string, mixed>
     */
    private function accountUpdateParams(ConnectAccountUpdate $update): array
    {
        return array_filter([
            'email' => $update->email,
            'business_profile' => $update->businessProfile !== [] ? $update->businessProfile : null,
            'capabilities' => $update->requestedCapabilities !== null
                ? $this->capabilityParams($update->requestedCapabilities)
                : null,
            'metadata' => $update->metadata !== [] ? $update->metadata : null,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Map a list of Stripe capability keys to the requested-capability shape, or
     * null when the list is empty (so array_filter drops the whole key).
     *
     * @param  list<string>  $capabilities
     * @return array<string, array{requested: bool}>|null
     */
    private function capabilityParams(array $capabilities): ?array
    {
        $params = [];

        foreach ($capabilities as $capability) {
            $params[$capability] = ['requested' => true];
        }

        return $params === [] ? null : $params;
    }

    /**
     * Wrap a Stripe Account (create/retrieve/update/delete/reject/all element)
     * into the lossless GatewayResponse envelope keyed on the acct_ id. A delete
     * returns an Account with deleted=true, surfaced verbatim in raw.
     */
    private function wrapAccount(StripeAccount $account): GatewayResponse
    {
        return new GatewayResponse(
            gatewayReference: (string) $account->id,
            raw: $account->toArray(),
        );
    }

    /**
     * Wrap a Stripe AccountLink into the transient, never-persisted Data\AccountLink.
     */
    private function wrapAccountLink(StripeAccountLink $link, AccountLinkType $type): AccountLink
    {
        $expiresAt = is_numeric($link->expires_at ?? null)
            ? (new \DateTimeImmutable)->setTimestamp((int) $link->expires_at)
            : null;

        return new AccountLink(
            url: is_string($link->url ?? null) ? $link->url : '',
            expiresAt: $expiresAt,
            type: $type,
        );
    }

    /**
     * v2.0.0 Wave 4 (Connect charge models): fold the per-charge ConnectContext
     * ($ctx->connect) into a PaymentIntent create call. Invoked ONLY inside the
     * `$ctx->connect !== null` branch of the FROZEN createIntent()/authorize()
     * primitives, so the no-connect path (params + idempotency key) is untouched.
     *
     *  - Direct: application_fee_amount + the Stripe-Account header (the pi_ lives
     *    ON the connected account). The header ALWAYS rides the PLATFORM api_key —
     *    the acct is a header, never a swapped secret. The charge-creation
     *    idempotency key is already acct-dimensioned upstream by
     *    GatewayManager::effectiveIdempotencyKey, so two sellers never collide.
     *  - Destination: transfer_data[destination] (+ optional amount) + on_behalf_of
     *    + application_fee_amount; NO header (the pi_ lives on the PLATFORM).
     *  - SeparateTransfer: transfer_group tag only; NO header (a normal platform
     *    charge — creating the transfer itself is Wave 5).
     *
     * @param  array<string, mixed>  $params
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function applyConnect(array $params, FlowContext $ctx): array
    {
        $connect = $ctx->connect;

        // Defensive: callers only invoke this inside `$ctx->connect !== null`.
        if ($connect === null) {
            return [$params, $this->requestOptions($ctx->idempotencyKey)];
        }

        $account = $connect->accountId;

        switch ($connect->model) {
            case ChargeModel::Direct:
                if ($connect->applicationFee !== null) {
                    $params['application_fee_amount'] = $connect->applicationFee->minorUnits();
                }
                // NIT (Wave 4.1): transfer_group is NOT forwarded on a DIRECT charge.
                // The pi_ is created ON the connected account (header-scoped) and the
                // funds are the seller's — the PLATFORM never creates a transfer to
                // group here, so transfer_group is not meaningful on this path. It is
                // kept ONLY on the platform-side branches (Destination / SeparateTransfer)
                // where the pi_ lives on the platform and a transfer can be grouped.
                $opts = $this->requestOptions($ctx->idempotencyKey, $account);
                break;

            case ChargeModel::Destination:
                $transferData = ['destination' => $account];
                if ($connect->transferAmount !== null) {
                    $transferData['amount'] = $connect->transferAmount->minorUnits();
                }
                $params['transfer_data'] = $transferData;
                $params['on_behalf_of'] = $connect->onBehalfOf ?? $account;
                if ($connect->applicationFee !== null) {
                    $params['application_fee_amount'] = $connect->applicationFee->minorUnits();
                }
                if ($connect->transferGroup !== null && $connect->transferGroup !== '') {
                    $params['transfer_group'] = $connect->transferGroup;
                }
                $opts = $this->requestOptions($ctx->idempotencyKey);
                break;

            case ChargeModel::SeparateTransfer:
            default:
                if ($connect->transferGroup !== null && $connect->transferGroup !== '') {
                    $params['transfer_group'] = $connect->transferGroup;
                }
                $opts = $this->requestOptions($ctx->idempotencyKey);
                break;
        }

        return [$params, $opts];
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

        $this->applyScaParam($params, $ctx);

        return $params + $ctx->gatewayOptions;
    }

    /**
     * Wire the config-declared `sca` flow param onto Stripe's 3DS control:
     * `sca => 'any'` forces `request_three_d_secure = 'any'` (always challenge);
     * `'required'` or an absent value omits it entirely, leaving Stripe's
     * `automatic` default. This is the ONLY 3DS knob and is shared by
     * paymentIntentParams() and setupIntentParams() (save_card symmetry).
     *
     * @param  array<string, mixed>  $params
     */
    private function applyScaParam(array &$params, FlowContext $ctx): void
    {
        if (($ctx->params['sca'] ?? null) === 'any') {
            $params['payment_method_options']['card']['request_three_d_secure'] = 'any';
        }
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
     * Gate a ManagesCustomers op: honesty check against Capability::ManageCustomers
     * (Stripe supports() is unconditionally true, so this never throws for Stripe
     * but keeps the interface contract explicit) PLUS the PLATFORM-ONLY guard.
     */
    private function guardCustomerOp(?string $connectedAccountId): void
    {
        if (! $this->supports(Capability::ManageCustomers)) {
            throw UnsupportedCapability::for($this->name(), Capability::ManageCustomers);
        }

        $this->guardPlatformOnly($connectedAccountId);
    }

    /**
     * PLATFORM-ONLY (v2.0.0): a non-null connected-account context on a customer op
     * is rejected with a clear error. Connect-customer support is deferred to v2.1
     * (requestOptions()'s $stripeAccount seam is the eventual home).
     */
    private function guardPlatformOnly(?string $connectedAccountId): void
    {
        if ($connectedAccountId !== null) {
            throw new GatewayConfigurationException(
                'Connected-account customer operations are not supported in v2.0.0 (platform-only). '.
                'Connect-customer support is deferred to v2.1.',
                ['gateway' => $this->name(), 'connected_account' => $connectedAccountId],
            );
        }
    }

    /**
     * Map a CustomerProfile onto Stripe's customers->create/update param shape.
     * address / shipping / preferred_locales / metadata are all optional.
     *
     * @return array<string, mixed>
     */
    private function customerParams(CustomerProfile $profile): array
    {
        return array_filter([
            'email' => $profile->email,
            'name' => $profile->name,
            'phone' => $profile->phone,
            'address' => $this->addressParams($profile->address),
            'shipping' => $this->shippingParams($profile),
            'preferred_locales' => $profile->preferredLocales !== [] ? array_values($profile->preferredLocales) : null,
            'metadata' => $profile->metadata !== [] ? $profile->metadata : null,
            'invoice_settings' => $profile->defaultPaymentMethod !== null
                ? ['default_payment_method' => $profile->defaultPaymentMethod]
                : null,
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * The Stripe address sub-object for a Data\Address, or null when nothing is set.
     *
     * @return array<string, string>|null
     */
    private function addressParams(?Address $address): ?array
    {
        if ($address === null) {
            return null;
        }

        $params = array_filter([
            'line1' => $address->line1,
            'line2' => $address->line2,
            'city' => $address->city,
            'state' => $address->state,
            'postal_code' => $address->postalCode,
            'country' => $address->country,
        ], static fn (?string $value): bool => $value !== null);

        return $params === [] ? null : $params;
    }

    /**
     * The Stripe shipping{name,phone,address} sub-object, or null when the profile
     * carries no shipping details. Stripe requires a name when shipping is set, so
     * this is only emitted when a shippingName or shippingAddress is present.
     *
     * @return array<string, mixed>|null
     */
    private function shippingParams(CustomerProfile $profile): ?array
    {
        $address = $this->addressParams($profile->shippingAddress);

        if ($profile->shippingName === null && $address === null) {
            return null;
        }

        return array_filter([
            'name' => $profile->shippingName ?? $profile->name,
            'phone' => $profile->shippingPhone,
            'address' => $address,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * The deterministic idempotency key a CustomerProfile carries in
     * metadata['pkg_idem'] (createOrGet's owner-segmented key), or '' (no header).
     */
    private function profileIdempotencyKey(CustomerProfile $profile): string
    {
        $key = $profile->metadata['pkg_idem'] ?? null;

        return is_string($key) ? $key : '';
    }

    /**
     * Wrap a Stripe Customer into the normalized CustomerResult. A delete returns
     * a Customer with deleted=true, surfaced verbatim as the deleted projection.
     */
    private function wrapCustomer(StripeCustomer $customer): CustomerResult
    {
        $raw = $customer->toArray();

        $invoiceSettings = $customer->invoice_settings ?? null;
        $default = $invoiceSettings instanceof StripeObject && is_string($invoiceSettings->default_payment_method ?? null)
            ? $invoiceSettings->default_payment_method
            : null;

        return new CustomerResult(
            reference: (string) $customer->id,
            email: is_string($customer->email ?? null) ? $customer->email : null,
            name: is_string($customer->name ?? null) ? $customer->name : null,
            phone: is_string($customer->phone ?? null) ? $customer->phone : null,
            defaultPaymentMethod: $default,
            deleted: (bool) ($customer->deleted ?? false),
            raw: $raw,
        );
    }

    /**
     * Wrap a Stripe PaymentMethod into the normalized PaymentMethodResult — reading
     * obj->type + obj->card->{brand,last4,exp_month,exp_year,fingerprint} so
     * VaultSync can close the v1 vault card-detail null limitation (caveat #2).
     */
    private function wrapPaymentMethod(StripePaymentMethod $pm): PaymentMethodResult
    {
        $card = $pm->card ?? null;
        $card = $card instanceof StripeObject ? $card : null;

        return new PaymentMethodResult(
            reference: (string) $pm->id,
            type: is_string($pm->type ?? null) ? $pm->type : 'card',
            brand: $card !== null && is_string($card->brand ?? null) ? $card->brand : null,
            last4: $card !== null && is_string($card->last4 ?? null) ? $card->last4 : null,
            expMonth: $card !== null && is_numeric($card->exp_month ?? null) ? (int) $card->exp_month : null,
            expYear: $card !== null && is_numeric($card->exp_year ?? null) ? (int) $card->exp_year : null,
            fingerprint: $card !== null && is_string($card->fingerprint ?? null) ? $card->fingerprint : null,
            customerReference: $this->objectReferenceOf($pm->customer),
            isDefault: false,
            raw: $pm->toArray(),
        );
    }

    /**
     * Map a FlowContext onto Stripe's setupIntents->create param shape. Mirrors
     * paymentIntentParams (automatic PMs when no explicit PM; confirm when one is
     * supplied) but never carries an amount — a SetupIntent moves no money.
     *
     * @return array<string, mixed>
     */
    private function setupIntentParams(FlowContext $ctx): array
    {
        $usage = is_string($ctx->params['usage'] ?? null) ? $ctx->params['usage'] : 'off_session';

        $params = array_filter([
            'customer' => $ctx->customer?->reference,
            'usage' => $usage,
            'payment_method' => $ctx->paymentMethod,
            'confirm' => $ctx->paymentMethod !== null ? true : null,
            'return_url' => $ctx->returnUrl,
            'metadata' => $ctx->metadata + ['pkg_idem' => $ctx->idempotencyKey],
        ], static fn (mixed $value): bool => $value !== null);

        // No explicit PM: let Stripe surface its automatic payment methods
        // (redirect/3DS driven client-side), exactly like createIntent.
        if ($ctx->paymentMethod === null) {
            $params['automatic_payment_methods'] = ['enabled' => true];
        }

        $this->applyScaParam($params, $ctx);

        return $params + $ctx->gatewayOptions;
    }

    /**
     * Wrap a Stripe SetupIntent into a GatewayResponse. The status maps through
     * StripeStatusMapper::fromSetupIntentStatus and the next-action reuses the SAME
     * client-confirm / redirect shape as a PaymentIntent (RedirectAction). The raw
     * carries the seti_'s payment_method (pm_) so the save path can harvest it.
     */
    private function wrapSetupIntent(SetupIntent $seti): GatewayResponse
    {
        $status = $this->status->fromSetupIntentStatus(
            (string) $seti->status,
            ['gateway_reference' => $seti->id],
        );

        return new GatewayResponse(
            gatewayReference: (string) $seti->id,
            status: $status,
            action: $this->actionForSetupIntent($seti),
            raw: $seti->toArray(),
        );
    }

    /**
     * Build the RedirectAction for a SetupIntent's next_action / client_secret —
     * the SAME shape actionForIntent() builds for a PaymentIntent (a redirect_to_url
     * carries an explicit URL; otherwise a pending client-side confirm surfaces the
     * client_secret). Duplicated rather than shared so the frozen createIntent path
     * stays byte-identical.
     */
    private function actionForSetupIntent(SetupIntent $seti): ?RedirectAction
    {
        $clientSecret = is_string($seti->client_secret) ? $seti->client_secret : null;

        $nextAction = $seti->next_action;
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

        if ($clientSecret !== null && $seti->status === 'requires_action') {
            return new RedirectAction(url: '', clientSecret: $clientSecret);
        }

        return null;
    }

    /**
     * Per-request options. The idempotency key is included ONLY when non-empty;
     * an empty key (idempotency disabled) omits the header entirely.
     *
     * $stripeAccount is the trailing Edge-2 (Connect) seam: when a non-null
     * connected-account id is supplied it rides as the Stripe-Account header.
     * For v2.0.0 customer ops it is ALWAYS null (platform-scoped — a non-null
     * connectedAccountId on any ManagesCustomers op is rejected up front by
     * guardPlatformOnly()), so this stays behavior-identical for the frozen
     * primitives, which never pass it.
     *
     * @return array<string, string>
     */
    private function requestOptions(string $idempotencyKey, ?string $stripeAccount = null): array
    {
        $opts = [];

        if ($idempotencyKey !== '') {
            $opts['idempotency_key'] = $idempotencyKey;
        }

        if ($stripeAccount !== null && $stripeAccount !== '') {
            $opts['stripe_account'] = $stripeAccount;
        }

        return $opts;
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
     * Wrap a Stripe Refund into the enriched RefundDetail. status maps 1:1 onto
     * RefundStatus; a user-provided reason maps onto RefundReason (Stripe's
     * internal expired_uncaptured_charge degrades to null via tryFrom). fr_ is
     * best-effort from the raw payload (may be null — documented). The parent
     * pi_ is the gatewayReference so a RefundDetail keys back to its payment.
     * $accountId is threaded from the caller (createRefund's request /
     * retrieve/cancel's arg) since a direct-charge account is not carried on the
     * Refund object itself.
     */
    private function wrapRefundDetail(Refund $refund, ?string $accountId = null): RefundDetail
    {
        $raw = $refund->toArray();
        $currency = strtoupper((string) $refund->currency);
        $amount = Money::ofMinor((int) $refund->amount, $currency);

        $paymentIntent = $this->paymentIntentReference($refund->payment_intent);
        $gatewayReference = $paymentIntent ?? (string) $refund->id;

        $status = (is_string($refund->status) ? RefundStatus::tryFrom($refund->status) : null)
            ?? RefundStatus::Pending;
        $reason = is_string($refund->reason) ? RefundReason::tryFrom($refund->reason) : null;

        $applicationFeeRefund = isset($raw['application_fee_refund']) && is_string($raw['application_fee_refund'])
            ? $raw['application_fee_refund']
            : null;

        $transferReversal = $this->objectReferenceOf($refund->transfer_reversal)
            ?? $this->objectReferenceOf($refund->source_transfer_reversal);

        return new RefundDetail(
            refundReference: (string) $refund->id,
            gatewayReference: $gatewayReference,
            chargeReference: $this->objectReferenceOf($refund->charge),
            amount: $amount,
            status: $status,
            reason: $reason,
            failureReason: is_string($refund->failure_reason) ? $refund->failure_reason : null,
            applicationFeeRefund: $applicationFeeRefund,
            transferReversal: $transferReversal,
            connectedAccountId: $accountId,
            raw: new GatewayResponse(
                gatewayReference: $gatewayReference,
                amountRefunded: $amount,
                raw: $raw,
            ),
        );
    }

    /**
     * Normalize an expandable Stripe field (a string id or an object exposing an
     * "id") to its string reference; null when neither.
     */
    private function objectReferenceOf(mixed $value): ?string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        if (is_object($value) && isset($value->id) && is_string($value->id) && $value->id !== '') {
            return $value->id;
        }

        return null;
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
