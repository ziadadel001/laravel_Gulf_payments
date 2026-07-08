<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Gulf\Payments\Concerns\Payable;
use Illuminate\Database\Eloquent\Model;

/**
 * A throwaway subject model exercising Concerns\Payable (write-side sugar
 * over HasPayments). Backed by a transient in-memory table created in the
 * test setUp.
 */
final class PayableBooking extends Model
{
    use Payable;

    protected $table = 'payable_bookings';

    protected $guarded = [];

    public $timestamps = false;
}
