<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\ManagesCustomers;
use Gulf\Payments\Contracts\SupportsSetupIntents;
use Gulf\Payments\Data\CustomerProfile;
use Gulf\Payments\Data\CustomerResult;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\PaymentMethodResult;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\PaymentStatus;

/**
 * A network-free driver implementing BOTH v2.0.0 Wave 2 side-interfaces
 * (ManagesCustomers + SupportsSetupIntents) so the CustomerManager surface and
 * the save_card flow can be exercised without Stripe.
 *
 *  - customer ops echo deterministically; createCustomer records every call (and
 *    the CustomerProfile it received) so tests can assert the createOrGet
 *    idempotency key (metadata['pkg_idem']) was threaded, and mints a cus_ keyed
 *    off that idempotency key so two calls with the SAME key yield the SAME cus_
 *    (Stripe idempotency modelled locally);
 *  - card ops (attach/retrieve/list) echo a canonical visa 4242 so the vault
 *    card-column population that closes the v1 vault-null caveat is exercised;
 *  - setup-intent ops are programmable (a GatewayResponse or a closure) so a test
 *    can model a RequiresAction (3DS) / Processing / Succeeded seti_;
 *  - parseWebhook() returns whatever NormalizedEvent has been queued via next()
 *    (mirrors WebhookDriver) so the seti_ mainline + customer/PM side-branch
 *    ingress can be driven through the real controller.
 */
final class CustomerManagementDriver implements GatewayDriver, ManagesCustomers, SupportsSetupIntents
{
    /** @var list<array{profile: CustomerProfile, connectedAccountId: ?string}> */
    public array $customerCalls = [];

    /** @var array<string, GatewayResponse|callable> */
    private array $programmed = [];

    private ?NormalizedEvent $next = null;

    /** @var array<string, bool> */
    private array $unsupported = [];

    public function program(string $op, GatewayResponse|callable $response): self
    {
        $this->programmed[$op] = $response;

        return $this;
    }

    public function next(NormalizedEvent $event): self
    {
        $this->next = $event;

        return $this;
    }

    public function markUnsupported(Capability $capability): self
    {
        $this->unsupported[$capability->name] = true;

        return $this;
    }

    public function name(): string
    {
        return 'custmgmt';
    }

    public function supports(Capability $capability): bool
    {
        return ! ($this->unsupported[$capability->name] ?? false);
    }

    // --- GatewayDriver primitives (deterministic) ----------------------------

    public function createIntent(FlowContext $ctx): GatewayResponse
    {
        return new GatewayResponse(
            gatewayReference: 'pi_cm_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::Succeeded,
            amountCaptured: $ctx->amount,
            raw: ['cm' => true],
        );
    }

    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: 'cs_cm_'.substr(md5($ctx->idempotencyKey), 0, 16), status: PaymentStatus::Processing, raw: ['cm' => true]);
    }

    public function authorize(FlowContext $ctx): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: 'pi_cm_'.substr(md5($ctx->idempotencyKey), 0, 16), status: PaymentStatus::RequiresCapture, amountAuthorized: $ctx->amount, raw: ['cm' => true]);
    }

    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Succeeded, amountCaptured: $amount, raw: ['cm' => true]);
    }

    public function void(string $gatewayReference): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Canceled, raw: ['cm' => true]);
    }

    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Refunded, amountRefunded: $amount, raw: ['cm' => true]);
    }

    public function retrieve(string $gatewayReference): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Succeeded, raw: ['cm' => true]);
    }

    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        return $this->next;
    }

    // --- SupportsSetupIntents ------------------------------------------------

    public function createSetupIntent(FlowContext $context): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('createSetupIntent', $context)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: 'seti_cm_'.substr(md5($context->idempotencyKey), 0, 16),
            status: PaymentStatus::Succeeded,
            raw: ['cm' => true, 'payment_method' => 'pm_cm_saved'],
        );
    }

    public function confirmSetupIntent(string $setupIntentReference, ?string $paymentMethod = null): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $setupIntentReference, status: PaymentStatus::Succeeded, raw: ['cm' => true]);
    }

    public function retrieveSetupIntent(string $setupIntentReference): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $setupIntentReference, status: PaymentStatus::Succeeded, raw: ['cm' => true, 'payment_method' => 'pm_cm_saved']);
    }

    // --- ManagesCustomers ----------------------------------------------------

    public function createCustomer(CustomerProfile $profile, ?string $connectedAccountId = null): CustomerResult
    {
        $this->customerCalls[] = ['profile' => $profile, 'connectedAccountId' => $connectedAccountId];

        $key = $profile->metadata['pkg_idem'] ?? null;
        // Stripe idempotency modelled locally: the SAME key yields the SAME cus_.
        $seed = is_string($key) && $key !== '' ? $key : ($profile->email ?? '').'|'.($profile->name ?? '');

        $reference = 'cus_cm_'.substr(md5($seed), 0, 16);

        return new CustomerResult(
            reference: $reference,
            email: $profile->email,
            name: $profile->name,
            phone: $profile->phone,
            defaultPaymentMethod: $profile->defaultPaymentMethod,
            raw: ['id' => $reference, 'cm' => true],
        );
    }

    public function retrieveCustomer(string $customerReference, ?string $connectedAccountId = null): CustomerResult
    {
        return new CustomerResult(reference: $customerReference, email: 'retrieved@example.test', raw: ['id' => $customerReference]);
    }

    public function updateCustomer(string $customerReference, CustomerProfile $profile, ?string $connectedAccountId = null): CustomerResult
    {
        return new CustomerResult(
            reference: $customerReference,
            email: $profile->email,
            name: $profile->name,
            phone: $profile->phone,
            defaultPaymentMethod: $profile->defaultPaymentMethod,
            raw: ['id' => $customerReference],
        );
    }

    public function deleteCustomer(string $customerReference, ?string $connectedAccountId = null): CustomerResult
    {
        return new CustomerResult(reference: $customerReference, deleted: true, raw: ['id' => $customerReference, 'deleted' => true]);
    }

    public function listCustomers(array $filters, ?string $startingAfter = null, int $limit = 20, ?string $connectedAccountId = null): array
    {
        return ['data' => [], 'hasMore' => false];
    }

    public function searchCustomers(string $query, ?string $page = null, int $limit = 20, ?string $connectedAccountId = null): array
    {
        $programmed = $this->programmed['searchCustomers'] ?? null;

        if (is_array($programmed)) {
            /** @var array{data: list<CustomerResult>, nextPage: ?string} $programmed */
            return $programmed;
        }

        return ['data' => [new CustomerResult(reference: 'cus_cm_search', email: 'searched@example.test')], 'nextPage' => null];
    }

    public function attachPaymentMethod(string $customerReference, string $paymentMethodReference, ?string $connectedAccountId = null): PaymentMethodResult
    {
        return $this->card($paymentMethodReference, $customerReference);
    }

    public function detachPaymentMethod(string $paymentMethodReference, ?string $connectedAccountId = null): PaymentMethodResult
    {
        return $this->card($paymentMethodReference, null);
    }

    public function listPaymentMethods(string $customerReference, ?string $type = 'card', ?string $connectedAccountId = null): array
    {
        return [
            $this->card('pm_cm_1', $customerReference),
            $this->card('pm_cm_2', $customerReference),
        ];
    }

    public function retrievePaymentMethod(string $paymentMethodReference, ?string $connectedAccountId = null): PaymentMethodResult
    {
        return $this->card($paymentMethodReference, null);
    }

    public function setDefaultPaymentMethod(string $customerReference, string $paymentMethodReference, ?string $connectedAccountId = null): CustomerResult
    {
        return new CustomerResult(reference: $customerReference, defaultPaymentMethod: $paymentMethodReference, raw: ['id' => $customerReference]);
    }

    private function card(string $reference, ?string $customerReference): PaymentMethodResult
    {
        return new PaymentMethodResult(
            reference: $reference,
            type: 'card',
            brand: 'visa',
            last4: '4242',
            expMonth: 8,
            expYear: 2032,
            fingerprint: 'fp_'.substr(md5($reference), 0, 10),
            customerReference: $customerReference,
            raw: ['id' => $reference],
        );
    }

    private function resolveProgrammed(string $op, mixed ...$args): ?GatewayResponse
    {
        $programmed = $this->programmed[$op] ?? null;

        if ($programmed instanceof GatewayResponse) {
            return $programmed;
        }

        if (is_callable($programmed)) {
            $value = $programmed(...$args);

            return $value instanceof GatewayResponse ? $value : null;
        }

        return null;
    }
}
