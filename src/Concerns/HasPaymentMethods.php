<?php

declare(strict_types=1);

namespace Gulf\Payments\Concerns;

use Gulf\Payments\Models\PaymentCustomer;
use Gulf\Payments\Models\PaymentMethod;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Read helpers for a customer-owning model over the vault module
 * (payment_customers + payment_methods).
 *
 * Mix onto the model that owns the gateway customer (User / Team / ...) — the
 * same model referenced by PaymentCustomer::owner(). Gives it its vaulted
 * PaymentCustomer rows and, through them, the saved PaymentMethod entries.
 *
 * These methods query the vault tables, so they only work when the customers +
 * vault modules are installed (their flags on AND tables present). With the
 * modules absent the relations/queries hit a missing table — call them only
 * behind app(SchemaFeatures::class)->enabled('vault'), or guard in your app.
 *
 * @mixin Model
 */
trait HasPaymentMethods
{
    /**
     * This owner's gateway customer identities (one per gateway/tenant).
     *
     * @return HasMany<PaymentCustomer, $this>
     */
    public function paymentCustomers(): HasMany
    {
        return $this->hasMany(PaymentCustomer::class, 'owner_id')
            ->where('owner_type', $this->getMorphClass());
    }

    /**
     * Every vaulted payment method across this owner's gateway customers.
     *
     * @return Collection<int, PaymentMethod>
     */
    public function paymentMethods(): Collection
    {
        $customerIds = $this->paymentCustomers()->pluck('id')->all();

        if ($customerIds === []) {
            /** @var Collection<int, PaymentMethod> $empty */
            $empty = PaymentMethod::query()->whereRaw('1 = 0')->get();

            return $empty;
        }

        /** @var Collection<int, PaymentMethod> $methods */
        $methods = PaymentMethod::query()
            ->whereIn('payment_customer_id', $customerIds)
            ->get();

        return $methods;
    }

    /**
     * This owner's default vaulted payment method, or null when none is flagged.
     */
    public function defaultPaymentMethod(): ?PaymentMethod
    {
        $customerIds = $this->paymentCustomers()->pluck('id')->all();

        if ($customerIds === []) {
            return null;
        }

        /** @var PaymentMethod|null $method */
        $method = PaymentMethod::query()
            ->whereIn('payment_customer_id', $customerIds)
            ->where('is_default', true)
            ->first();

        return $method;
    }
}
