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
}
