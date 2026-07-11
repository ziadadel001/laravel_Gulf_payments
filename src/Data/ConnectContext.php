<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

use Gulf\Payments\Enums\ChargeModel;

/**
 * The per-charge Connect input threaded through the EXISTING flows via the
 * trailing-nullable FlowContext.$connect. It rides the FROZEN createIntent()/
 * authorize() primitives: the connect params (application_fee_amount /
 * transfer_data / on_behalf_of / Stripe-Account header) are emitted ONLY inside
 * the `$ctx->connect !== null` branch, so the no-connect path stays
 * byte-identical.
 *
 * The builder verbs assemble this at RUNTIME (config carries no logic):
 * - ->directTo($accountRef, $fee)            → model: Direct, applicationFee
 * - ->onBehalfOf($accountRef, $transferTo, $fee?) → model: Destination,
 *   transferAmount, applicationFee, onBehalfOf
 * - ->transferGroup($group)                  → sets $transferGroup (tags the
 *   platform charge for separate charges+transfers; the transfer op is Wave 5)
 *
 * $accountId is the connected account reference (acct_). For a DIRECT charge it
 * becomes the Stripe-Account header (persisted on the ledger row as
 * payments.connected_account_id so follow-ups replay it); for a DESTINATION
 * charge it is the transfer_data[destination] / on_behalf_of target and no
 * header is sent.
 */
final readonly class ConnectContext
{
    public function __construct(
        public string $accountId,
        public ChargeModel $model,
        public ?Money $applicationFee = null,
        public ?string $onBehalfOf = null,
        public ?Money $transferAmount = null,
        public ?string $transferGroup = null,
    ) {}
}
