<?php

declare(strict_types=1);

namespace Gulf\Payments\Enums;

/**
 * The single mechanism for asking a driver "can you do X?".
 *
 * Flows declare requiredCapabilities(); ConfigValidator checks them against
 * GatewayDriver::supports() at BOOT, so a misconfigured flow fails on deploy
 * rather than on the first customer charge.
 */
enum Capability
{
    case CreateIntent;
    case HostedCheckout;
    case Authorize;
    case Capture;
    case PartialCapture;
    case Void;
    case Refund;
    case PartialRefund;
    case ThreeDSecure;
    case OffSession;          // save-card / off-session charge
    case NativeIdempotency;
    case Webhooks;
    case NativeEventDedup;     // gateway supplies a stable, unique-per-logical-event id

    // --- v2.0.0 Wave 1 (refunds): additive, appended cases ---
    case RefundManagement;     // the enriched refund surface (Contracts\SupportsRefundManagement)
    case CancelRefund;         // canceling a requires_action refund

    // --- v2.0.0 Wave 2 (customers + vault writeback): additive, appended cases ---
    case ManageCustomers;      // the customer surface (Contracts\ManagesCustomers)
    case SetupIntent;          // SetupIntents + the save_card flow (Contracts\SupportsSetupIntents)

    // --- v2.0.0 Wave 3 (connected accounts): additive, appended case ---
    case ConnectedAccounts;    // the connect surface (Contracts\SupportsConnectedAccounts): account CRUD + links

    // --- v2.0.0 Wave 4 (connect charge models): additive, appended cases ---
    case DirectCharge;         // Stripe-Account header + application_fee_amount (pi_ on the connected account)
    case DestinationCharge;    // transfer_data[destination] + on_behalf_of + application_fee_amount (pi_ on the platform)

    // --- v2.0.0 Wave 5 (money movement): additive, appended cases ---
    case Transfers;            // the transfer surface (Contracts\SupportsTransfers); SeparateChargesAndTransfers rides this
    case Payouts;              // the payout + application-fee-refund surface (Contracts\SupportsPayouts)
}
