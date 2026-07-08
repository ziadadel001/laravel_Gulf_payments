<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Stripe;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;

/**
 * Verifies a Stripe webhook signature (with tolerance) and normalizes the event
 * into a NormalizedEvent (SPEC §6.2).
 *
 *  - Signature / timestamp failure -> WebhookSignatureException (ingress 400).
 *  - Unrecognized / irrelevant type -> null (ingress 200-ignores).
 *  - gatewayReference is normalized to the "pi_..." id even for charge.* events
 *    (refunds/disputes carry a charge whose payment_intent is the key), so the
 *    ledger keys consistently.
 *  - occurredAt comes from the event's own `created` timestamp (the monotonic
 *    guard against out-of-order delivery).
 */
final class StripeWebhookParser
{
    public function __construct(
        private readonly StripeConfig $config,
        private readonly StripeStatusMapper $status,
    ) {}

    /**
     * @param  array<string, mixed>  $headers
     *
     * @throws WebhookSignatureException
     */
    public function parse(string $payload, array $headers): ?NormalizedEvent
    {
        $secret = $this->config->webhookSecret;
        if ($secret === null || $secret === '') {
            throw WebhookSignatureException::for('stripe', 'no_webhook_secret_configured');
        }

        $signature = $this->signatureHeader($headers);

        try {
            $event = Webhook::constructEvent(
                $payload,
                $signature,
                $secret,
                $this->config->webhookTolerance,
            );
        } catch (SignatureVerificationException $e) {
            throw WebhookSignatureException::for('stripe', $e->getMessage(), [], $e);
        } catch (\UnexpectedValueException $e) {
            throw WebhookSignatureException::for('stripe', 'invalid_payload', [], $e);
        }

        $type = (string) $event->type;
        $mappedStatus = $this->status->fromEventType($type);
        if ($mappedStatus === null) {
            return null; // well-formed but irrelevant event type
        }

        /** @var array<string, mixed> $raw */
        $raw = $event->toArray();
        /** @var array<string, mixed> $object */
        $object = $this->eventObject($raw);

        $reference = $this->gatewayReference($object);
        if ($reference === null) {
            return null; // cannot key it to a payment; ignore
        }

        return new NormalizedEvent(
            eventId: (string) $event->id,
            type: $type,
            gatewayReference: $reference,
            status: $mappedStatus,
            occurredAt: $this->occurredAt($event->created),
            amountAuthorized: $this->amountAuthorized($type, $object),
            amountCaptured: $this->amountCaptured($type, $object),
            amountRefunded: $this->amountRefunded($type, $object),
            raw: $raw,
        );
    }

    /**
     * @param  array<string, mixed>  $headers
     */
    private function signatureHeader(array $headers): string
    {
        // Laravel's Request::headers->all() lowercases keys and wraps values in
        // arrays; Stripe's own convention is "Stripe-Signature". Handle both.
        foreach (['Stripe-Signature', 'stripe-signature'] as $key) {
            if (! array_key_exists($key, $headers)) {
                continue;
            }

            $value = $headers[$key];
            if (is_array($value)) {
                $value = $value[0] ?? '';
            }

            return (string) $value;
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function eventObject(array $raw): array
    {
        $object = $raw['data']['object'] ?? [];

        return is_array($object) ? $object : [];
    }

    /**
     * Normalize any event object to the "pi_..." reference the ledger keys on
     * — EXCEPT for a Payout object (WAVE 2), which has no payment_intent at
     * all and is keyed on its own "po_..." id instead (WebhookController
     * routes payout.* entirely around the payment-matching pipeline, so this
     * reference is never used to findByReference() a payments row).
     *
     * @param  array<string, mixed>  $object
     */
    private function gatewayReference(array $object): ?string
    {
        $type = $object['object'] ?? null;

        // PaymentIntent events: the object IS the payment intent.
        if ($type === 'payment_intent' && isset($object['id']) && is_string($object['id'])) {
            return $object['id'];
        }

        // Charge / refund / dispute events carry a payment_intent field. A
        // Checkout Session ALSO carries one once completed — the pi_ branch here
        // wins for checkout.session.completed so the canonical reference is the
        // payment intent.
        $paymentIntent = $object['payment_intent'] ?? null;
        if (is_string($paymentIntent) && $paymentIntent !== '') {
            return $paymentIntent;
        }

        // FOLLOW-UP #1: a payment-mode Checkout Session has NO payment_intent at
        // creation, so wrapCheckoutSession() keyed the ledger row on the session's
        // OWN 'cs_...' id. When a checkout.session.* event carries no
        // payment_intent (notably checkout.session.expired, and an early
        // .completed on some API shapes) fall back to that cs_ id rather than
        // dropping the event to null — otherwise the abandoned row would be stuck
        // Created forever and the completed row unreachable. WebhookController's
        // ingress also tries this session id when the pi_ lookup misses, then
        // applyEventResult upgrades the row cs_ -> pi_ on completion.
        if ($type === 'checkout.session' && isset($object['id']) && is_string($object['id']) && $object['id'] !== '') {
            return $object['id'];
        }

        // WAVE 2: Payout events (payout.paid/failed/updated) — no payment_intent
        // exists at all; key on the payout's own id.
        if ($type === 'payout' && isset($object['id']) && is_string($object['id'])) {
            return $object['id'];
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function amountAuthorized(string $type, array $object): ?Money
    {
        if ($type !== 'payment_intent.amount_capturable_updated') {
            return null;
        }

        $amount = $object['amount_capturable'] ?? null;
        $currency = $object['currency'] ?? null;
        if (! is_numeric($amount) || ! is_string($currency)) {
            return null;
        }

        return Money::ofMinor((int) $amount, strtoupper($currency));
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function amountCaptured(string $type, array $object): ?Money
    {
        if ($type !== 'payment_intent.succeeded') {
            return null;
        }

        $amount = $object['amount_received'] ?? null;
        $currency = $object['currency'] ?? null;
        if (! is_numeric($amount) || ! is_string($currency)) {
            return null;
        }

        return Money::ofMinor((int) $amount, strtoupper($currency));
    }

    /**
     * @param  array<string, mixed>  $object
     */
    private function amountRefunded(string $type, array $object): ?Money
    {
        if ($type !== 'charge.refunded' && $type !== 'charge.refund.updated') {
            return null;
        }

        $amount = $object['amount_refunded'] ?? null;
        $currency = $object['currency'] ?? null;
        if (! is_numeric($amount) || ! is_string($currency)) {
            return null;
        }

        return Money::ofMinor((int) $amount, strtoupper($currency));
    }

    private function occurredAt(mixed $created): \DateTimeInterface
    {
        $timestamp = is_numeric($created) ? (int) $created : time();

        return (new \DateTimeImmutable)->setTimestamp($timestamp);
    }
}
