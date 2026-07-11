<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Gulf\Payments\Concerns\HasConnectedAccount;
use Illuminate\Database\Eloquent\Model;

/**
 * A throwaway seller/vendor model exercising Concerns\HasConnectedAccount (the
 * connected-account owner trait) in isolation. Backed by a transient in-memory
 * table created in the test setUp, and giving the trait a real usage site so
 * Larastan L8 analyses it against a concrete model (the VaultOwner/CustomerOwner
 * precedent).
 */
final class ConnectOwner extends Model
{
    use HasConnectedAccount;

    protected $table = 'connect_owners';

    protected $guarded = [];

    public $timestamps = false;
}
