<?php

declare(strict_types=1);

namespace Gulf\Payments\Enums;

/**
 * The refund-reason vocabulary (Wave 1: refunds).
 *
 * These three are the ONLY reasons a caller may SUPPLY to the gateway — they map
 * 1:1 onto Stripe's user-provided `reason` values (duplicate / fraudulent /
 * requested_by_customer). Stripe may additionally REPORT the internal
 * `expired_uncaptured_charge` reason on an inbound Refund object, but a caller
 * can never request it; wrapRefundDetail() therefore reads inbound reasons with
 * a null-tolerant tryFrom() so that internal value degrades to null rather than
 * throwing (it is intentionally NOT a case here).
 */
enum RefundReason: string
{
    case Duplicate = 'duplicate';
    case Fraudulent = 'fraudulent';
    case RequestedByCustomer = 'requested_by_customer';
}
