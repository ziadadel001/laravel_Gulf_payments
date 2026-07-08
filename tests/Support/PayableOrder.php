<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Gulf\Payments\Concerns\HasPayments;
use Illuminate\Database\Eloquent\Model;

/**
 * A throwaway subject model exercising Concerns\HasPayments in isolation.
 * Backed by a transient in-memory table created in the test setUp.
 */
final class PayableOrder extends Model
{
    use HasPayments;

    protected $table = 'payable_orders';

    protected $guarded = [];

    public $timestamps = false;
}
