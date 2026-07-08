<?php

declare(strict_types=1);

namespace Gulf\Payments\Database\Factories;

use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * Test factory for the owned 'payments' ledger row.
 *
 * The default state is a fresh 'created' row with a zeroed amount ledger and a
 * USD 10.00 authorized/target amount. Named states cover the common lifecycle
 * checkpoints the M1+ suites assert against.
 *
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * @var class-string<Payment>
     */
    protected $model = Payment::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'uuid' => (string) Str::orderedUuid(),
            'idempotency_key' => (string) Str::orderedUuid(),
            'flow' => 'pay_now',
            'gateway' => 'stripe',
            'strategy' => 'payment_intent',
            'gateway_reference' => null,
            'status' => PaymentStatus::Created,
            'currency' => 'USD',
            'amount_authorized' => 0,
            'amount_captured' => 0,
            'amount_refunded' => 0,
            'tenant_id' => null,
            'last_event_at' => null,
            'metadata' => [],
            'expires_at' => null,
            'balance_due' => null,
            'balance_due_at' => null,
            'saved_payment_method' => null,
            'parent_id' => null,
        ];
    }

    /**
     * A newly created intent with a gateway reference but no funds moved.
     */
    public function created(): static
    {
        return $this->state(fn (): array => [
            'status' => PaymentStatus::Created,
            'gateway_reference' => 'pi_'.Str::random(24),
            'amount_authorized' => 1000,
        ]);
    }

    /**
     * A held authorization (book_pay_later): funds authorized, not captured.
     */
    public function authorized(): static
    {
        return $this->state(fn (): array => [
            'status' => PaymentStatus::Authorized,
            'gateway_reference' => 'pi_'.Str::random(24),
            'amount_authorized' => 10000,
            'amount_captured' => 0,
        ]);
    }

    /**
     * A captured / paid row.
     */
    public function succeeded(): static
    {
        return $this->state(fn (): array => [
            'status' => PaymentStatus::Succeeded,
            'gateway_reference' => 'pi_'.Str::random(24),
            'amount_authorized' => 10000,
            'amount_captured' => 10000,
        ]);
    }

    /**
     * A fully refunded row.
     */
    public function refunded(): static
    {
        return $this->state(fn (): array => [
            'status' => PaymentStatus::Refunded,
            'gateway_reference' => 'pi_'.Str::random(24),
            'amount_authorized' => 10000,
            'amount_captured' => 10000,
            'amount_refunded' => 10000,
        ]);
    }
}
