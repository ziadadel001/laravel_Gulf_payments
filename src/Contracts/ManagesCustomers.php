<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

use Gulf\Payments\Data\CustomerProfile;
use Gulf\Payments\Data\CustomerResult;
use Gulf\Payments\Data\PaymentMethodResult;

/**
 * OPTIONAL side-interface (v2.0.0 Wave 2): a driver implements this when the
 * gateway exposes first-class customer objects (create / retrieve / update /
 * delete / list / search) and a payment-method vault (attach / detach / list /
 * retrieve / set-default), beyond the frozen GatewayDriver surface.
 *
 * The FROZEN GatewayDriver contract is UNTOUCHED — the customer surface rides
 * entirely on this separate interface, instanceof-gated exactly like
 * Contracts\SupportsRefundManagement / SupportsReturnConfirmation. An
 * implementing driver SHOULD requireCapability(Capability::ManageCustomers) at
 * the top of each op so a driver that offers the interface but disclaims the
 * capability fails loudly rather than silently.
 *
 * PLATFORM-ONLY in v2.0.0: every op carries a trailing
 * `?string $connectedAccountId = null` reserved for Edge-2 (v2.1). A NON-NULL
 * $connectedAccountId MUST be REJECTED with a clear error in v2.0.0 — connected-
 * account customers are out of scope. list/search return driver-layer array
 * shapes (the CustomerManager surface re-wraps them as Collections).
 */
interface ManagesCustomers
{
    /**
     * Create a gateway customer from a CustomerProfile. Returns the minted
     * "cus_..." plus echoed contact fields as a CustomerResult.
     */
    public function createCustomer(CustomerProfile $profile, ?string $connectedAccountId = null): CustomerResult;

    /**
     * Retrieve a single customer by its "cus_..." reference.
     */
    public function retrieveCustomer(string $customerReference, ?string $connectedAccountId = null): CustomerResult;

    /**
     * Update a customer identified by its "cus_..." reference from a
     * CustomerProfile (partial update — only the set fields are sent).
     */
    public function updateCustomer(string $customerReference, CustomerProfile $profile, ?string $connectedAccountId = null): CustomerResult;

    /**
     * Delete a customer by its "cus_..." reference. Returns a CustomerResult
     * with deleted=true (the gateway's {id, deleted:true} projection).
     */
    public function deleteCustomer(string $customerReference, ?string $connectedAccountId = null): CustomerResult;

    /**
     * List customers matching $filters (e.g. ['email' => ...]), cursor-paginated
     * on the gateway "starting_after" convention.
     *
     * @param  array<string, mixed>  $filters
     * @return array{data: list<CustomerResult>, hasMore: bool}
     */
    public function listCustomers(array $filters, ?string $startingAfter = null, int $limit = 20, ?string $connectedAccountId = null): array;

    /**
     * Search customers via the gateway search API (Stripe Search: eventual
     * consistency ~1min, not all regions), page-token paginated.
     *
     * @return array{data: list<CustomerResult>, nextPage: ?string}
     */
    public function searchCustomers(string $query, ?string $page = null, int $limit = 20, ?string $connectedAccountId = null): array;

    /**
     * Attach a payment method ("pm_...") to a customer ("cus_...").
     */
    public function attachPaymentMethod(string $customerReference, string $paymentMethodReference, ?string $connectedAccountId = null): PaymentMethodResult;

    /**
     * Detach a payment method ("pm_...") from its customer.
     */
    public function detachPaymentMethod(string $paymentMethodReference, ?string $connectedAccountId = null): PaymentMethodResult;

    /**
     * List a customer's payment methods of $type (default "card").
     *
     * @return list<PaymentMethodResult>
     */
    public function listPaymentMethods(string $customerReference, ?string $type = 'card', ?string $connectedAccountId = null): array;

    /**
     * Retrieve a single payment method by its "pm_..." reference — surfaces
     * brand/last4/exp_month/exp_year/fingerprint + type so VaultSync can close
     * the vault card-detail null limitation (caveat #2).
     */
    public function retrievePaymentMethod(string $paymentMethodReference, ?string $connectedAccountId = null): PaymentMethodResult;

    /**
     * Set a customer's default payment method (Stripe: durable only via
     * invoice_settings.default_payment_method). Returns the updated customer.
     */
    public function setDefaultPaymentMethod(string $customerReference, string $paymentMethodReference, ?string $connectedAccountId = null): CustomerResult;
}
