<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Gulf\Payments\Concerns\HasGatewayCustomer;
use Gulf\Payments\Concerns\HasPayments;
use Illuminate\Database\Eloquent\Model;

/**
 * A throwaway customer-owning model exercising Concerns\HasGatewayCustomer (the
 * write-aware gateway-customer trait) and Concerns\HasPayments (the read-side
 * ledger accessors, including the Wave-2 save_card exclusion in isPaid()).
 * Backed by a transient in-memory table created in the test setUp, and giving
 * both traits a real usage site so Larastan L8 analyses them against a concrete
 * model.
 */
final class CustomerOwner extends Model
{
    use HasGatewayCustomer;
    use HasPayments;

    protected $table = 'customer_owners';

    protected $guarded = [];

    public $timestamps = false;
}
