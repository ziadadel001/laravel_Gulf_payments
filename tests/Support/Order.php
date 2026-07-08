<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Illuminate\Database\Eloquent\Model;

/**
 * A throwaway subject model for exercising ->for($subject) morph attachment.
 * Backed by a transient in-memory table created in the test setUp.
 */
final class Order extends Model
{
    protected $table = 'test_orders';

    protected $guarded = [];

    public $timestamps = false;
}
