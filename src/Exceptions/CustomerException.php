<?php

declare(strict_types=1);

namespace Gulf\Payments\Exceptions;

/**
 * A customer-management operation could not proceed as requested — e.g. create()
 * was called for an owner that already has a mirrored gateway customer, which
 * would mint a duplicate "cus_..." on the gateway and then violate the
 * owner-unique local index.
 *
 * Concrete PaymentException so callers keep their single catch (the base is
 * abstract); the message is actionable and the context bag carries the offending
 * gateway/owner. The manager throws this BEFORE the gateway call so no orphan
 * gateway customer is ever created.
 */
final class CustomerException extends PaymentException
{
    public static function ownerAlreadyMapped(string $gateway, string $ownerType): self
    {
        return new self(
            "This owner ([{$ownerType}]) already has a [{$gateway}] customer; use customers()->createOrGet() ".
            'to fetch or adopt it, or customers()->update() to modify it. create() would mint a duplicate '.
            'gateway customer and then violate the owner-unique index.',
            ['gateway' => $gateway, 'owner_type' => $ownerType],
        );
    }
}
