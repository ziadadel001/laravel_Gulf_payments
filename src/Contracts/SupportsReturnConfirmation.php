<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Exceptions\WebhookSignatureException;

/**
 * OPTIONAL side-interface (Wave 4): a driver implements this when the gateway
 * confirms a payment via a browser return (GET redirect back to the app) rather
 * than — or in addition to — a server-to-server webhook. This unblocks every
 * hosted-page-first PSP (Tap / PayTabs / Moyasar) and PayPal's approve-return.
 *
 * The FROZEN GatewayDriver contract is UNTOUCHED — return ingress rides entirely
 * on this separate interface + the new WebhookController::return() action. A
 * driver that does NOT implement this yields a 404 on the return route.
 *
 * parseReturn() is the return-URL analogue of parseWebhook(): it verifies the
 * gateway's own integrity signal for a return (an HMAC/MD5 over the query, a
 * server-side retrieve, etc.) and normalizes it into a NormalizedEvent, OR:
 *   - throws WebhookSignatureException on a verification failure (ingress 400);
 *   - returns null for an irrelevant / unconfirmable return (ingress 200-ignores).
 *
 * The resulting NormalizedEvent MUST honor the same $eventId determinism contract
 * as a webhook (see NormalizedEvent + Support\EventDedup): the deterministic key
 * lets a browser return and its later webhook redelivery collapse onto the same
 * dedupe slot, so a payment is never applied twice.
 */
interface SupportsReturnConfirmation
{
    /**
     * @param  array<string, mixed>  $query  The return URL's query parameters.
     * @param  array<string, mixed>  $headers  The request headers (Laravel shape).
     *
     * @throws WebhookSignatureException
     */
    public function parseReturn(array $query, array $headers): ?NormalizedEvent;
}
