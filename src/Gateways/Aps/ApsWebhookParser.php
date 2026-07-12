<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\Aps;

use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Support\EventDedup;

/**
 * Owns APS inbound VERIFICATION (the Response-phrase SHA signature, via ApsSignature)
 * and the SINGLE normalization of an APS feedback param set into a NormalizedEvent
 * (design §4.3–§4.7). It occupies the PaymobWebhookParser / PayTabsWebhookParser slot,
 * and APS is the direct Paymob analogue on TWO axes: the fail-closed empty-secret guard
 * AND the alternate-reference re-key (merchant_reference → fort_id).
 *
 * ── ONE param family, ONE normalize owner (design §4.3) ───────────────────────
 * Unlike PayTabs (snake_case IPN vs camelCase return), BOTH APS inbound channels — the
 * signed browser return feedback and the signed server notification — deliver the SAME
 * flat param family (command, merchant_reference, amount, currency, fort_id,
 * response_code, status, response_message, signature, …). They are verified with the
 * SAME Response phrase and normalized by the SAME owner (fromFeedback); the channels
 * differ ONLY in how the bytes arrive:
 *   - fromWebhook(payload, headers): content-sniff decode of the raw body (a leading `{`
 *     → json_decode; else parse_str for a form-urlencoded notification — Open Decision 2),
 *     then verify + fromFeedback. The `signature` is a BODY FIELD (APS uses no header).
 *   - fromReturn(query, headers): the POST-forwarding stub delivers the fields as query
 *     params; lossless because the §5 pre-image is built from KEY/VALUE PAIRS, never the
 *     transport bytes. Verified + normalized DIRECTLY (the Paymob posture — the return
 *     feedback is signed over its full param set, so no inline retrieve is needed;
 *     contrast PayTabs, whose return carried no amount/type and had to retrieve).
 * Both channels share the SAME owner ⇒ the SAME component ⇒ the SAME dedupe slot by
 * construction (§4.6) — a return and its notification twin collapse.
 *
 * ── Reference model — fort_id canonical, merchant_reference the creation key (§4.1) ──
 * APS's Redirection initiation makes NO API call, so the only creation-time handle is our
 * own merchant_reference; no fort_id exists until APS processes the payment. So every
 * event emits gatewayReference = fort_id AND alternateReferences = [merchant_reference]:
 * the FIRST confirmation matches the merchant_reference-keyed row and the ingress re-keys
 * it to fort_id (the shipped Paymob order-id → txn-id mechanism, WebhookController); every
 * later event's primary lookup hits fort_id directly and the alternate loop stays dormant.
 *
 * ── The two status-routing rulings baked in here (§0.4/§0.5) ──────────────────
 *   - a `04` capture confirmation → NULL (200-ignore): a capture feedback carries THIS
 *     capture's amount, not the cumulative, and this pure verify+normalize cannot classify
 *     full-vs-partial. Mapping it to Succeeded would prematurely close a partially-captured
 *     hold (requires_capture → succeeded is legal, so nothing downstream catches it) — the
 *     Tap-F1 / PayTabs premature-close class. The synchronous capture() path (which does the
 *     disambiguating CHECK_STATUS follow-up) + reconcile own capture truth.
 *   - a `06` refund → status-confirm with amountRefunded === null (the Tap F1 posture
 *     verbatim): PaymentTransitioner::applyLedger OVERLAYS amountRefunded (absolute, never
 *     accumulates), so writing the per-refund figure would REGRESS the cumulative on the
 *     2nd+ partial (the MyFatoorah-blocker class). The API refund() path returns the
 *     increment PaymentManager accumulates; the per-refund minor is kept ONLY as the dedupe
 *     discriminator so two distinct partials never collide.
 *
 * ── Dedupe / eventId (design §4.6) — fixed sentinel (NativeEventDedup ❌) ──────
 * APS carries no delivery/event id and the two channels share no per-transition timestamp,
 * so the timestamp axis is EXCLUDED from the key and the MyFatoorah/Tabby/Tap/PayTabs
 * fixed-sentinel epoch stands in. Uniqueness rides the canonical fort_id + a status
 * component with a captured-money / refund-money discriminator, computed off the SAME
 * param family on both channels → identical by construction. occurredAt stays now()-UTC
 * (the feedback carries no documented timestamp) and drives only the monotonic stale guard.
 */
final class ApsWebhookParser
{
    /**
     * The synthesized event type, IDENTICAL on both channels so observers see ONE logical
     * event type per transition, and matching NO WebhookController side-branch (payout /
     * customer / connect / transfer / dispute / refund-lifecycle all start with a different
     * prefix) — APS transitions are MAINLINE (the Tap/Tabby/PayTabs precedent).
     */
    private const TYPE = 'aps.payment_updated';

    /**
     * The FIXED sentinel fed to EventDedup::key() — NEVER the event time (design §4.6). APS
     * exposes no per-transition timestamp on either channel, so the timestamp axis is
     * excluded from the key and this constant stands in its place.
     */
    private const DEDUPE_EPOCH = '2000-01-01T00:00:00+00:00';

    private readonly string $responsePhrase;

    private readonly ApsSignature $signature;

    private readonly EventDedup $dedup;

    /**
     * Mirrors the package's parser convention (Paymob/Tap/PayTabs (config, status[, dedup])):
     * the parser owns verification, building its own ApsSignature from the config's TWO
     * phrases + sha_type. The Response phrase is retained for the fail-closed empty-secret
     * guard (a plain SHA over a known-empty phrase is attacker-computable). EventDedup is a
     * pure helper, injectable for tests but defaulted so the provider's (config, status)
     * binding stays a two-argument call.
     */
    public function __construct(
        ApsConfig $config,
        private readonly ApsStatusMapper $status,
        ?EventDedup $dedup = null,
    ) {
        $this->responsePhrase = $config->shaResponsePhrase;
        $this->signature = new ApsSignature(
            $config->shaRequestPhrase,
            $config->shaResponsePhrase,
            $config->shaType,
        );
        $this->dedup = $dedup ?? new EventDedup;
    }

    /**
     * Verify + normalize a server notification (POST; a JSON or form-urlencoded body — APS
     * uses no signature header, so `signature` is a BODY FIELD). Returns null for a
     * capture-confirmation notification (200-ignore, §0.4).
     *
     * @param  array<string, mixed>  $headers  Laravel's lower-cased header bag (unused — APS
     *                                         has no signature header; kept for the contract).
     *
     * @throws WebhookSignatureException
     */
    public function fromWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        // (1) Fail CLOSED on an empty configured Response phrase — BEFORE touching the body.
        // hash($type, ''.concat.'') is attacker-computable, so an unset phrase would accept
        // forged notifications (the Paymob requireHmacSecret precedent).
        if ($this->responsePhrase === '') {
            throw WebhookSignatureException::for('aps', 'missing_webhook_secret');
        }

        // (2) Content-sniff decode the raw body (Open Decision 2 — both a JSON and a
        // form-urlencoded notification verify identically; the pre-image is field-based).
        $params = $this->decode($payload);
        if ($params === null) {
            throw WebhookSignatureException::for('aps', 'invalid_payload');
        }

        // (3) Read the `signature` FIELD (APS uses no header). Absent/empty → not verifiable.
        $received = $this->fieldValue($params, 'signature');
        if ($received === '') {
            throw WebhookSignatureException::for('aps', 'missing_signature');
        }

        // (4) Response-phrase SHA over the received non-empty params minus `signature`.
        if (! $this->signature->verifyResponse($params, $received)) {
            throw WebhookSignatureException::for('aps', 'signature_mismatch');
        }

        // (5) A confirmable APS feedback carries BOTH ids (§4.1).
        if ($this->fieldValue($params, 'fort_id') === '' || $this->fieldValue($params, 'merchant_reference') === '') {
            throw WebhookSignatureException::for('aps', 'invalid_payload');
        }

        return $this->fromFeedback($params);
    }

    /**
     * Verify + normalize a browser return feedback (the signed Direct Transaction Feedback
     * form-POST, forwarded verbatim as a query by the app-side stub, design §4.5). Unlike
     * PayTabs, APS's return is signed over its FULL param set (status/amount/ids), so it is
     * normalized DIRECTLY through the SAME owner as the webhook — the return collapses onto
     * the webhook's dedupe slot by construction and there is NO PaymentRepository coupling.
     *
     * Returns null for a non-APS return (no signature + no ids) or a verified-but-
     * unconfirmable return (no ids) → the ingress 200-ignores.
     *
     * @param  array<string, mixed>  $query  The return's key/value pairs (forwarded query).
     * @param  array<string, mixed>  $headers
     *
     * @throws WebhookSignatureException
     */
    public function fromReturn(array $query, array $headers): ?NormalizedEvent
    {
        // Fail CLOSED on an empty configured Response phrase FIRST — the APS return IS signed
        // (unlike MyFatoorah/Tap), so the Paymob dual-channel guard protects it too.
        if ($this->responsePhrase === '') {
            throw WebhookSignatureException::for('aps', 'missing_webhook_secret');
        }

        $received = $this->fieldValue($query, 'signature');
        $fortId = $this->fieldValue($query, 'fort_id');
        $merchantRef = $this->fieldValue($query, 'merchant_reference');

        // Not an APS return at all → 200-ignore.
        if ($received === '' && $fortId === '' && $merchantRef === '') {
            return null;
        }

        // An APS feedback MUST be signed.
        if ($received === '') {
            throw WebhookSignatureException::for('aps', 'missing_signature');
        }

        if (! $this->signature->verifyResponse($query, $received)) {
            throw WebhookSignatureException::for('aps', 'signature_mismatch');
        }

        // Verified but no confirmable id pair → 200-ignore.
        if ($fortId === '' || $merchantRef === '') {
            return null;
        }

        return $this->fromFeedback($query);
    }

    /**
     * The SINGLE normalization owner (design §4.4) — consumes an APS feedback param family
     * (the verified notification body OR the verified return query, the SAME shape) and
     * emits the canonical NormalizedEvent. Both channels call this after verification, so
     * they collapse onto ONE dedupe slot. Returns null for a `04` capture confirmation
     * (§0.4). Public so the conformance kit can drive it directly.
     *
     * @param  array<string, mixed>  $params
     *
     * @throws UnmappedGatewayStatus
     */
    public function fromFeedback(array $params): ?NormalizedEvent
    {
        $status2 = $this->twoDigit($params);

        // §0.4 — a capture confirmation cannot classify full-vs-partial; the API capture()
        // path (CHECK_STATUS follow-up) + reconcile own capture truth. Premature-Succeeded
        // hazard averted by 200-ignoring it here.
        if ($status2 === '04') {
            return null;
        }

        $fortId = $this->scalar($params['fort_id'] ?? null);
        $merchantRef = $this->scalar($params['merchant_reference'] ?? null);
        $currency = strtoupper($this->scalar($params['currency'] ?? null));
        // APS amounts are MINOR-UNIT integers already (e.g. "1000" = USD 10.00) and the
        // whole param set is signature-covered → gateway-grade, no brick conversion inbound.
        $amountMinor = $this->intMinor($params['amount'] ?? null);

        // §0.5 — a refund is STATUS CONFIRMATION only, amountRefunded === null. The
        // per-refund minor is retained ONLY as the dedupe discriminator so two distinct
        // partial refunds never collide; the per-refund figure stays observable in `raw`.
        if ($status2 === '06') {
            return new NormalizedEvent(
                eventId: $this->dedup->key('aps', $fortId, 'refunded:'.$amountMinor, $this->sentinel()),
                type: self::TYPE,
                gatewayReference: $fortId,
                status: PaymentStatus::Refunded,
                occurredAt: $this->occurredAt(),
                amountRefunded: null,
                raw: $params,
                alternateReferences: $this->alternates($merchantRef),
            );
        }

        $status = $this->status->map($status2, ['gateway_reference' => $fortId, 'type' => self::TYPE]);

        return new NormalizedEvent(
            eventId: $this->dedup->key(
                'aps',
                $fortId,
                $this->statusComponent($status, $status2, $amountMinor),
                $this->sentinel(),
            ),
            type: self::TYPE,
            gatewayReference: $fortId,
            status: $status,
            occurredAt: $this->occurredAt(),
            // status 02 → the held amount rides the same integrity envelope as the status.
            amountAuthorized: $status === PaymentStatus::RequiresCapture
                ? $this->money($amountMinor, $currency)
                : null,
            // status 14 → the captured total (applyEventResult overlays it).
            amountCaptured: $status === PaymentStatus::Succeeded
                ? $this->money($amountMinor, $currency)
                : null,
            raw: $params,
            alternateReferences: $this->alternates($merchantRef),
        );
    }

    /**
     * The canonical 2-digit status: the first 2 chars of a 5-digit `response_code`, falling
     * back to the `status` field when response_code is absent/not-5-digits — the
     * response_code prefix WINS on disagreement (design §4.4, the void-doc typo lesson). The
     * canonical owner of this logic is ApsStatusMapper; it is re-derived here (a 4-line
     * read) so the parser can ROUTE on the 2-digit status (04/06) BEFORE mapping, without
     * widening the mapper's surface.
     *
     * @param  array<string, mixed>  $params
     */
    private function twoDigit(array $params): string
    {
        $responseCode = $this->scalar($params['response_code'] ?? null);

        if (preg_match('/^\d{5}$/', $responseCode) === 1) {
            return substr($responseCode, 0, 2);
        }

        return $this->scalar($params['status'] ?? null);
    }

    /**
     * Content-sniff decode the raw notification body (design §4.3, Open Decision 2): a
     * leading `{`/`[` → json_decode; otherwise parse_str (form-urlencoded). Null when the
     * body is empty or does not decode to a non-empty array.
     *
     * @return array<string, mixed>|null
     */
    private function decode(string $payload): ?array
    {
        $trimmed = ltrim($payload);
        if ($trimmed === '') {
            return null;
        }

        if ($trimmed[0] === '{' || $trimmed[0] === '[') {
            /** @var mixed $decoded */
            $decoded = json_decode($payload, true);

            return is_array($decoded) && $decoded !== [] ? $decoded : null;
        }

        parse_str($payload, $out);
        if ($out === []) {
            return null;
        }

        // Normalize to string keys (parse_str can yield int keys) so the return type is a
        // clean array<string, mixed> the single normalize owner consumes.
        $normalized = [];
        foreach ($out as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }

    /**
     * The EventDedup status component (design §4.6): the mapped status EXTENDED with a
     * captured-money discriminator for the succeeded state (so two distinct partial
     * captures never collide) and the 2-digit status for a failure (so distinct failure
     * states stay distinct). Both channels compute the identical value off the same param
     * family → the cross-channel collapse holds. (Refund is handled in its own branch.)
     */
    private function statusComponent(PaymentStatus $status, string $status2, int $amountMinor): string
    {
        return match ($status) {
            PaymentStatus::Succeeded => 'succeeded:'.$amountMinor,
            PaymentStatus::RequiresCapture => 'requires_capture',
            PaymentStatus::Processing => 'processing',
            PaymentStatus::Canceled => 'canceled',
            PaymentStatus::Failed => 'failed:'.$status2,
            PaymentStatus::Refunded => 'refunded:'.$amountMinor,
            default => $status->value,
        };
    }

    /**
     * alternateReferences = [merchant_reference] whenever present (design §4.1 — the Paymob
     * re-key). Empty only defensively (a verified feedback always carries it).
     *
     * @return list<string>
     */
    private function alternates(string $merchantRef): array
    {
        return $merchantRef !== '' ? [$merchantRef] : [];
    }

    /**
     * occurredAt = now()-UTC (design §4.4): the APS feedback carries no documented
     * timestamp. It drives ONLY the monotonic stale guard; the dedupe uses the fixed
     * sentinel, so a real-clock occurredAt never breaks the cross-channel collapse.
     */
    private function occurredAt(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
    }

    private function sentinel(): \DateTimeImmutable
    {
        return new \DateTimeImmutable(self::DEDUPE_EPOCH);
    }

    /**
     * The integer minor units of an APS amount field — already a minor-unit integer STRING
     * (e.g. "1000"). Non-numeric / absent → 0 (reconcile then supplies truth).
     */
    private function intMinor(mixed $value): int
    {
        $string = $this->scalar($value);

        return preg_match('/^-?\d+$/', $string) === 1 ? (int) $string : 0;
    }

    private function money(int $minor, string $currency): ?Money
    {
        if ($currency === '') {
            return null;
        }

        return Money::ofMinor($minor, $currency);
    }

    /**
     * Case-insensitively read a single field value from a param/query bag. '' when absent or
     * non-scalar (the Tap/MyFatoorah/PayTabs helper).
     *
     * @param  array<string, mixed>  $bag
     */
    private function fieldValue(array $bag, string $name): string
    {
        $name = strtolower($name);
        foreach ($bag as $key => $value) {
            if (strtolower((string) $key) === $name) {
                return is_scalar($value) ? (string) $value : '';
            }
        }

        return '';
    }

    private function scalar(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if ($value === null || is_array($value)) {
            return '';
        }

        return (string) $value;
    }
}
