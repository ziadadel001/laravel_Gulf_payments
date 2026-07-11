<?php

declare(strict_types=1);

namespace Gulf\Payments\Facades;

use Gulf\Payments\PaymentManager;
use Illuminate\Support\Facades\Facade;

/**
 * The canonical public facade (SPEC §4.6). The singular Payment facade is a
 * registered alias resolving to the same PaymentManager accessor.
 *
 * @method static \Gulf\Payments\PendingPaymentBuilder flow(?string $name = null)
 * @method static \Gulf\Payments\PendingPaymentBuilder charge(\Gulf\Payments\Data\Money $amount)
 * @method static \Gulf\Payments\PendingPaymentBuilder forSubject(\Illuminate\Database\Eloquent\Model $subject)
 * @method static \Gulf\Payments\Contracts\PaymentRecord|null find(string $uuid)
 * @method static \Gulf\Payments\Contracts\GatewayDriver gateway(?string $name = null)
 * @method static \Gulf\Payments\PaymentManager extend(string $name, \Closure $factory)
 * @method static \Gulf\Payments\PaymentManager registerFlow(string $name, string $class)
 * @method static \Gulf\Payments\PendingPayment capture(string $uuid, ?\Gulf\Payments\Data\Money $amount = null)
 * @method static \Gulf\Payments\PendingPayment void(string $uuid)
 * @method static \Gulf\Payments\PendingPayment refund(string $uuid, ?\Gulf\Payments\Data\Money $amount = null, ?string $reason = null)
 * @method static \Gulf\Payments\RefundManager refunds()
 * @method static \Gulf\Payments\CustomerManager customers()
 * @method static \Gulf\Payments\ConnectManager connect()
 * @method static \Gulf\Payments\PendingPayment settleBalance(string $uuid)
 * @method static object fake()
 *
 * @see PaymentManager
 */
final class Payments extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return PaymentManager::class;
    }
}
