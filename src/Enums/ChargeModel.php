<?php

declare(strict_types=1);

namespace Gulf\Payments\Enums;

/**
 * The three Stripe Connect CHARGE MODELS, chosen at RUNTIME by a builder verb
 * (->directTo / ->onBehalfOf / ->transferGroup) — config carries no logic.
 *
 * - Direct: the PaymentIntent lives ON the connected account (Stripe-Account
 *   header + application_fee_amount); the seller is merchant-of-record.
 * - Destination: the PaymentIntent lives on the PLATFORM (transfer_data
 *   [destination] + on_behalf_of + application_fee_amount); the platform is
 *   merchant-of-record and funds settle to the connected account.
 * - SeparateTransfer: a normal platform charge TAGGED with transfer_group; the
 *   transfer op itself is Wave 5 (this model only tags the charge in Wave 4).
 */
enum ChargeModel: string
{
    case Direct = 'direct';
    case Destination = 'destination';
    case SeparateTransfer = 'separate_transfer';
}
