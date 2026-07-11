<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Stripe;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Stripe\Event as StripeEvent;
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
        $event = $this->constructEvent($payload, $headers, $this->config->webhookSecret);

        return $this->normalize($event, null);
    }

    /**
     * v2.0.0 Wave 3 (Connect): verify + normalize an event off the SEPARATE
     * connect webhook stream. Verification uses the connect signing secret (NEVER
     * the main webhookSecret). The event's top-level 'account' (the acct_) is
     * carried on the returned NormalizedEvent::$connectedAccountId, which the
     * connect ingress folds into the acct-prefixed dedupe key.
     *
     * account.* events are NOT payment events (StripeStatusMapper::fromEventType
     * does not map them), so they are normalized directly here — keyed on the
     * acct_ with an inert placeholder status (the connect ingress routes them to
     * ConnectedAccountSync, never the transitioner). Every other connect event
     * type reuses the normal payment normalization (so a Wave-4 direct-charge pi_
     * event still resolves to its pi_), carrying the same connectedAccountId.
     *
     * @param  array<string, mixed>  $headers
     *
     * @throws WebhookSignatureException
     */
    public function parseConnect(string $payload, array $headers): ?NormalizedEvent
    {
        $event = $this->constructEvent($payload, $headers, $this->config->connectWebhookSecret);

        $account = is_string($event->account ?? null) && $event->account !== '' ? $event->account : null;

        if (str_starts_with((string) $event->type, 'account.')) {
            // FU-1 (Wave 3 followup): only the two account.* subtypes the ingress
            // actually side-branches (WebhookController::isConnectAccountEvent) are
            // normalized; every OTHER account.* subtype
            // (account.external_account.*, account.application.authorized, ...) is a
            // well-formed-but-irrelevant event → return null → a clean 200-ignore,
            // mirroring normalize()'s unrecognized-type path. This keeps noise
            // account.* events out of the main transaction (they never fell to a
            // payment row, but a 202-unmatched round-trip was avoidable overhead).
            if ($event->type !== 'account.updated' && $event->type !== 'account.application.deauthorized') {
                return null;
            }

            return $this->normalizeAccountEvent($event, $account);
        }

        return $this->normalize($event, $account);
    }

    /**
     * Verify a raw webhook body against $secret (with tolerance) and return the
     * Stripe Event. A missing secret or a bad signature/payload is a
     * WebhookSignatureException (the ingress translates it to 400). Shared by
     * parse() (main secret) and parseConnect() (connect secret).
     *
     * @param  array<string, mixed>  $headers
     *
     * @throws WebhookSignatureException
     */
    private function constructEvent(string $payload, array $headers, ?string $secret): StripeEvent
    {
        if ($secret === null || $secret === '') {
            throw WebhookSignatureException::for('stripe', 'no_webhook_secret_configured');
        }

        $signature = $this->signatureHeader($headers);

        try {
            return Webhook::constructEvent(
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
    }

    /**
     * Normalize a verified payment-class Stripe Event into a NormalizedEvent, or
     * null for a well-formed but irrelevant type / an object that cannot be keyed
     * to a payment. $connectedAccountId is null for the main stream and the acct_
     * for the connect stream (identical shape otherwise).
     */
    private function normalize(StripeEvent $event, ?string $connectedAccountId): ?NormalizedEvent
    {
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
            connectedAccountId: $connectedAccountId,
        );
    }

    /**
     * Normalize an account.* connect event. The acct_ reference comes from the
     * event's top-level 'account' (account.application.deauthorized carries an
     * Application object at data.object, so object.id is NOT the account),
     * falling back to data.object.id for account.updated (where the object IS the
     * account). Status is an inert Processing placeholder — the connect ingress
     * routes account.* to ConnectedAccountSync and NEVER to the transitioner.
     */
    private function normalizeAccountEvent(StripeEvent $event, ?string $account): ?NormalizedEvent
    {
        /** @var array<string, mixed> $raw */
        $raw = $event->toArray();
        /** @var array<string, mixed> $object */
        $object = $this->eventObject($raw);

        $reference = $account ?? (is_string($object['id'] ?? null) && $object['id'] !== '' ? $object['id'] : null);

        if ($reference === null || $reference === '') {
            return null;
        }

        return new NormalizedEvent(
            eventId: (string) $event->id,
            type: (string) $event->type,
            gatewayReference: $reference,
            status: PaymentStatus::Processing,
            occurredAt: $this->occurredAt($event->created),
            raw: $raw,
            connectedAccountId: $account,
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

        // WAVE 2 (save_card): a SetupIntent object has NO payment_intent — key on
        // its own seti_ id. This is the seti_ REFERENCE ROUND-TRIP (the cs_ lesson):
        // a save_card row is keyed on the seti_, so a setup_intent.* webhook is
        // matched by findByReference(seti_) through the UNCHANGED mainline pipeline.
        if ($type === 'setup_intent' && isset($object['id']) && is_string($object['id'])) {
            return $object['id'];
        }

        // WAVE 2 (customers/vault): a Customer / PaymentMethod object has no
        // payment_intent either — key on its own cus_ / pm_ id. WebhookController's
        // customer-class SIDE BRANCH routes these to CustomerSync/VaultSync BEFORE
        // findByReference, so this reference never keys a payments row.
        if ($type === 'customer' && isset($object['id']) && is_string($object['id'])) {
            return $object['id'];
        }

        if ($type === 'payment_method' && isset($object['id']) && is_string($object['id'])) {
            return $object['id'];
        }

        // Charge / refund / dispute events carry a payment_intent field. A
        // Checkout Session ALSO carries one once completed — the pi_ branch here
        // wins for checkout.session.completed so the canonical reference is the
        // payment intent.
        //
        // WAVE 1 (refunds): a bare Refund object (object === 'refund', carried by
        // refund.created/updated/failed AND charge.refund.updated) lands here too
        // — it always carries payment_intent, so the NormalizedEvent keys on the
        // parent pi_ and WebhookController::ingest can findByReference() the
        // payment before routing to the isRefundLifecycleEvent side branch. The
        // refund's OWN re_ id (used by RefundSync to identify the refund row)
        // lives on data.object.id in $event->raw, not in this canonical reference.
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

        // WAVE 5 (Money movement): a Transfer object (transfer.created/reversed/
        // updated) has no payment_intent — key on its own "tr_..." id.
        // WebhookController's transfer-class SIDE BRANCH routes these to TransferSync
        // BEFORE findByReference, so this reference never keys a payments row.
        if ($type === 'transfer' && isset($object['id']) && is_string($object['id'])) {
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
