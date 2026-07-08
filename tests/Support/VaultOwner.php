<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Gulf\Payments\Concerns\HasPaymentMethods;
use Illuminate\Database\Eloquent\Model;

/**
 * A throwaway customer-owning model exercising Concerns\HasPaymentMethods in
 * isolation (the vault module read helpers). Backed by a transient in-memory
 * table created in the test setUp. Also gives the trait a real usage site so
 * Larastan L8 analyses it against a concrete model.
 */
final class VaultOwner extends Model
{
    use HasPaymentMethods;

    protected $table = 'vault_owners';

    protected $guarded = [];

    public $timestamps = false;
}
