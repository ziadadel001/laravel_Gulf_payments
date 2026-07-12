<?php

declare(strict_types=1);

namespace Gulf\Payments\Gateways\MyFatoorah;

use Gulf\Payments\Contracts\SupportsReturnConfirmation;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Enums\ActionType;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\GatewayUnavailableException;
use Gulf\Payments\Exceptions\PaymentException;
use Gulf\Payments\Exceptions\WebhookSignatureException;
use Gulf\Payments\Gateways\AbstractGateway;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\URL;

/**
 * The MyFatoorah (Kuwait / GCC / MENA aggregator) driver — the package's THIRD
 * real gateway and the first realization of the hosted-page-first PSP family
 * (DESIGN §2, §3). It extends AbstractGateway (so every disclaimed primitive
 * inherits the capability-gated UnsupportedCapability throw for free) and
 * implements SupportsReturnConfirmation (so the browser CallBackUrl/ErrorUrl
 * redirect lights up the return-URL ingress). The frozen GatewayDriver contract
 * is untouched.
 *
 * Posture: smallest-viable-solid-driver — hosted_checkout + refund (full / partial
 * / repeated partial) + Webhook V2 + a retrieve-confirmed browser return. Every
 * disclaim is LOUD (supports() honesty + AbstractGateway's gate + ConfigValidator
 * boot check), never silent: v2 has no capture/void/intent primitive, so
 * Authorize/Capture/Void/CreateIntent (and the customer/vault/connect surfaces)
 * are honest false.
 *
 * ── Auth (DESIGN §1) ─────────────────────────────────────────────────────────
 * ONE Bearer token on every call — `Authorization: Bearer {api_token}` — attached
 * once in http() via withToken (single-scheme, unlike Paymob's two per-call
 * schemes). Tokens are COUNTRY-SCOPED and the base_url must match the token's
 * country; a multi-country merchant runs one configured gateway block per country.
 * Every call rides Concerns\SendsHttpRequests (the shared retryable 5xx/429/
 * transport → GatewayUnavailableException split). No SDK — zero new composer deps.
 *
 * ── Envelope discipline (DESIGN §3.6) ────────────────────────────────────────
 * Every v2 response wraps {IsSuccess, Message, ValidationErrors, Data}. The driver
 * treats a 2xx with `IsSuccess !== true` as an ERROR and routes it through
 * MyFatoorahErrorMapper exactly like a non-2xx — apiPost() is the single choke
 * point for both.
 *
 * ── Reference model (DESIGN §4) — single-axis InvoiceId, no re-keying ─────────
 * The ledger key is ALWAYS the InvoiceId. It round-trips through every channel
 * (SendPayment response Data.InvoiceId → the row's gateway_reference; the payment
 * webhook's Data.Invoice.Id; the refund webhook's Data.ReferencedInvoice.Id; the
 * browser return's ?paymentId → GetPaymentStatus → Data.InvoiceId), so the row is
 * never re-keyed, alternateReferences is always [] (kept byte-identical in the
 * parser), and refund()/retrieve() receive the InvoiceId straight off the row.
 */
final class MyFatoorahGateway extends AbstractGateway implements SupportsReturnConfirmation
{
    /** GetPaymentStatus / MakeRefund KeyType for the single ledger axis (DESIGN §4). */
    private const KEY_TYPE_INVOICE = 'InvoiceId';

    /** GetPaymentStatus KeyType for the browser-return confirmation (DESIGN §3.5). */
    private const KEY_TYPE_PAYMENT = 'PaymentId';

    /**
     * SendPayment NotificationOption: response-body-only — MyFatoorah sends no
     * email/SMS (the package performs the redirect itself), which also avoids the
     * EML/SMS required-field coupling. Overridable via gatewayOptions (DESIGN §3.1).
     */
    private const NOTIFICATION_LINK = 'LNK';

    public function __construct(
        private readonly MyFatoorahConfig $config,
        private readonly MyFatoorahStatusMapper $status,
        private readonly MyFatoorahErrorMapper $errors,
        private readonly MyFatoorahWebhookParser $parser,
    ) {}

    public function name(): string
    {
        return 'myfatoorah';
    }

    /**
     * The HONEST capability table (DESIGN §2). Everything not listed here is
     * false — AbstractGateway's gate then throws UnsupportedCapability for the
     * disclaimed primitives (Authorize/Capture/Void/CreateIntent — v2 has no
     * capture/void/intent endpoint to implement), and ConfigValidator fails a flow
     * at boot if it requires one MyFatoorah does not support (e.g.
     * pay_now/payment_intent → CreateIntent, book_pay_later → Authorize).
     */
    public function supports(Capability $capability): bool
    {
        return match ($capability) {
            Capability::HostedCheckout,
            Capability::Refund,
            Capability::PartialRefund,
            Capability::ThreeDSecure,
            Capability::Webhooks => true,
            default => false,
        };
    }

    /**
     * The initiation primitive (DESIGN §3.1): POST {base}/v2/SendPayment, then
     * redirect the customer to the returned hosted checkout page (Data.InvoiceURL),
     * where they pick KNET/mada/cards/Apple Pay themselves. The ledger row is keyed
     * on Data.InvoiceId (the single axis); CustomerReference/UserDefinedField echo
     * losslessly in raw().
     */
    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        $this->requireCapability(Capability::HostedCheckout);

        $envelope = $this->apiPost(
            '/v2/SendPayment',
            $this->sendPaymentBody($ctx),
            ['operation' => 'create_checkout_session', 'reference' => $ctx->idempotencyKey],
        );

        $data = $this->dataNode($envelope);

        return new GatewayResponse(
            gatewayReference: $this->scalar($data['InvoiceId'] ?? null),
            status: $this->status->fromCreate(),
            action: new RedirectAction(
                url: $this->scalar($data['InvoiceURL'] ?? null),
                method: 'GET',
                type: ActionType::Redirect,
            ),
            // Lossless: the full envelope (IsSuccess/Message/Data incl. the
            // CustomerReference/UserDefinedField echo) rides here.
            raw: $envelope,
        );
    }

    /**
     * Refund a captured invoice (DESIGN §3.2): POST {base}/v2/MakeRefund by
     * InvoiceId. Partial + repeated sequential partials are supported (Amount);
     * a null (full) refund resolves Data.InvoiceValue via one retrieve() first.
     * $reason is recorded as MyFatoorah's Comment. There is NO idempotency on v2
     * MakeRefund — the package ledger/dedup layer is the guard ("send one refund
     * request each time").
     */
    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        $this->requireCapability(Capability::Refund);

        $amountString = $amount !== null
            ? $this->toMajorUnits($amount)
            : $this->fullRefundAmount($gatewayReference);

        $envelope = $this->apiPost(
            '/v2/MakeRefund',
            array_filter([
                'Key' => $gatewayReference,
                'KeyType' => self::KEY_TYPE_INVOICE,
                'Amount' => $amountString,
                'Comment' => $reason,
                'ServiceChargeOnCustomer' => false,
            ], static fn (mixed $value): bool => $value !== null),
            ['operation' => 'refund', 'reference' => $gatewayReference],
        );

        $data = $this->dataNode($envelope);

        return new GatewayResponse(
            // The ORIGINAL InvoiceId — the row key never changes (DESIGN §4).
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Refunded,
            amountRefunded: $this->refundedMoney($data, $amount?->currency()),
            // RefundId / RefundReference / RefundInvoiceId ride here losslessly.
            raw: $data,
        );
    }

    /**
     * The reconciliation primitive (DESIGN §3.3): POST {base}/v2/GetPaymentStatus
     * by InvoiceId (the single axis — no Paymob-style try-then-fallback). Projected
     * over the REST vocabulary (status table B); the authoritative amount is emitted
     * only when Succeeded.
     */
    public function retrieve(string $gatewayReference): GatewayResponse
    {
        $data = $this->inquire($gatewayReference, self::KEY_TYPE_INVOICE);

        return $this->wrapInquiry($data, $gatewayReference);
    }

    /**
     * Verify + normalize a Webhook V2 delivery (POST, JSON) — delegated to the
     * shared parser (DESIGN §3.4). Unlike Paymob, the return type stays
     * ?NormalizedEvent: MyFatoorah has genuinely-irrelevant event codes (3-7) and a
     * CANCELED refund, all of which the parser 200-ignores by returning null; a
     * bad/absent signature throws WebhookSignatureException → ingress 400.
     *
     * @param  array<string, mixed>  $headers
     */
    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        return $this->parser->fromWebhook($payload, $headers);
    }

    /**
     * Confirm a payment from the browser return (DESIGN §3.5) — RETRIEVE-BASED.
     * The CallBackUrl/ErrorUrl redirect is UNSIGNED (it carries only ?paymentId),
     * so the integrity signal is a SERVER-SIDE retrieve, which the
     * SupportsReturnConfirmation contract explicitly sanctions. Normalization is
     * delegated to the parser so eventId synthesis has ONE owner and a return
     * collapses onto the SAME dedupe slot as its webhook.
     *
     *   - no ?paymentId (case-insensitive) → null (unconfirmable → ingress 200-ignore);
     *   - a MyFatoorah "not found / invalid key" error → WebhookSignatureException
     *     (a forged paymentId must not 200 → ingress 400);
     *   - a transport failure → GatewayUnavailableException propagates (the return
     *     ingress 500s; the webhook remains the authoritative channel).
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $headers
     */
    public function parseReturn(array $query, array $headers): ?NormalizedEvent
    {
        $paymentId = $this->paymentIdFrom($query);
        if ($paymentId === '') {
            return null;
        }

        try {
            $data = $this->inquire($paymentId, self::KEY_TYPE_PAYMENT);
        } catch (GatewayUnavailableException $e) {
            // Transport / 5xx — the webhook remains authoritative; let it propagate.
            throw $e;
        } catch (PaymentException $e) {
            // Not found / invalid key: an unconfirmable (or forged) paymentId must
            // never 200 — surface it as a signature-class failure (ingress 400).
            throw WebhookSignatureException::for('myfatoorah', 'unconfirmable_return', [], $e);
        }

        return $this->parser->fromInquiry($data, $paymentId);
    }

    /**
     * The SendPayment request body (DESIGN §3.1). Explicit keys win;
     * $ctx->gatewayOptions is merged additively afterwards (UserDefinedField,
     * Language, InvoiceItems, CustomerMobile, ... — the documented-unportable
     * passthrough convention, same as Paymob).
     *
     * @return array<string, mixed>
     */
    private function sendPaymentBody(FlowContext $ctx): array
    {
        $body = array_filter([
            // Decimal MAJOR units as an exact-scale STRING ("12.500" KWD) — never a
            // float, never minor units (DESIGN §6).
            'InvoiceValue' => $this->toMajorUnits($ctx->amount),
            'DisplayCurrencyIso' => $ctx->amount->currency(),
            'CustomerName' => $this->customerName($ctx),
            'CustomerEmail' => $this->nullableString($ctx->customer?->email),
            'NotificationOption' => self::NOTIFICATION_LINK,
            // The merchant correlation echoed end-to-end (→ webhook
            // Invoice.ExternalIdentifier, HMAC-covered).
            'CustomerReference' => $ctx->idempotencyKey !== '' ? $ctx->idempotencyKey : null,
            'CallBackUrl' => $ctx->returnUrl,
            'ErrorUrl' => $ctx->cancelUrl ?? $ctx->returnUrl,
            // Per-request override of the portal webhook URL (the portal Webhook V2
            // feature must still be ON for signing — installer note).
            'WebhookUrl' => $this->webhookUrl(),
            'ExpiryDate' => $ctx->expiresAt?->format(\DateTimeInterface::ATOM),
        ], static fn (mixed $value): bool => $value !== null);

        // gatewayOptions is additive; the explicit keys above always win.
        return $body + $ctx->gatewayOptions;
    }

    /**
     * MyFatoorah requires CustomerName; fall back to a neutral placeholder when the
     * FlowContext carries no customer name (DESIGN §3.1).
     */
    private function customerName(FlowContext $ctx): string
    {
        $customer = $ctx->customer;
        $name = $customer !== null ? trim((string) $customer->name) : '';

        return $name !== '' ? $name : 'Customer';
    }

    /**
     * The full-refund amount (DESIGN §3.2): one retrieve() resolves Data.InvoiceValue
     * as the exact decimal string. GetPaymentStatus does not expose refunded-so-far,
     * so a full refund AFTER prior partials is rejected by MyFatoorah (→ the error
     * mapper's refund_exceeds_remaining decline) — documented: pass explicit amounts
     * when chaining partials.
     */
    private function fullRefundAmount(string $gatewayReference): string
    {
        $data = $this->inquire($gatewayReference, self::KEY_TYPE_INVOICE);
        $value = $data['InvoiceValue'] ?? null;

        return is_scalar($value) ? (string) $value : '0';
    }

    /**
     * Project a GetPaymentStatus Data node onto a GatewayResponse for reconciliation
     * (DESIGN §3.3). Queried by InvoiceId, so there is no specific attempt to match —
     * the invoice rollup drives table B (Paid → Succeeded, Pending → Processing).
     *
     * @param  array<string, mixed>  $data
     */
    private function wrapInquiry(array $data, string $fallbackReference): GatewayResponse
    {
        $invoiceId = $this->scalar($data['InvoiceId'] ?? null);
        if ($invoiceId === '') {
            $invoiceId = $fallbackReference;
        }

        $status = $this->status->fromInquiry(
            $this->scalar($data['InvoiceStatus'] ?? null),
            null,
            ['gateway_reference' => $invoiceId, 'operation' => 'retrieve'],
        );

        return new GatewayResponse(
            gatewayReference: $invoiceId,
            status: $status,
            amountCaptured: $this->capturedMoney($status, $data),
            raw: $data,
        );
    }

    /**
     * amountCaptured for a Succeeded inquiry: Money::of(InvoiceValue, currency),
     * the currency taken from a transaction's Currency (fallback PaidCurrency). Null
     * when not Succeeded or the amount/currency is unresolvable (reconcile then
     * supplies truth).
     *
     * @param  array<string, mixed>  $data
     */
    private function capturedMoney(PaymentStatus $status, array $data): ?Money
    {
        if ($status !== PaymentStatus::Succeeded) {
            return null;
        }

        $value = $data['InvoiceValue'] ?? null;
        $currency = $this->inquiryCurrency($data);
        if (! is_scalar($value) || $currency === '') {
            return null;
        }

        try {
            return Money::of((string) $value, $currency);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The currency of the first InvoiceTransactions[] attempt carrying one
     * (Currency, fallback PaidCurrency), upper-cased. '' when none is present.
     *
     * @param  array<string, mixed>  $data
     */
    private function inquiryCurrency(array $data): string
    {
        $transactions = $data['InvoiceTransactions'] ?? null;
        if (! is_array($transactions)) {
            return '';
        }

        foreach ($transactions as $txn) {
            if (! is_array($txn)) {
                continue;
            }

            $currency = $this->scalar($txn['Currency'] ?? null);
            if ($currency === '') {
                $currency = $this->scalar($txn['PaidCurrency'] ?? null);
            }

            if ($currency !== '') {
                return strtoupper($currency);
            }
        }

        return '';
    }

    /**
     * amountRefunded from a MakeRefund Data.Amount, keyed to the CALLER-supplied
     * currency ($amount?->currency()); null when the currency is unresolvable (a
     * full refund passes no amount) — reconcile then supplies the authoritative
     * figure (DESIGN §3.2).
     *
     * @param  array<string, mixed>  $data
     */
    private function refundedMoney(array $data, ?string $currency): ?Money
    {
        $value = $data['Amount'] ?? null;
        if (! is_scalar($value) || $currency === null || $currency === '') {
            return null;
        }

        try {
            return Money::of((string) $value, $currency);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Read the payment id from the return query CASE-INSENSITIVELY across
     * paymentId / PaymentId / paymentid (the exact casing is unverified — DESIGN
     * Open Decision 2, so any casing resolves). '' when absent/non-scalar.
     *
     * @param  array<string, mixed>  $query
     */
    private function paymentIdFrom(array $query): string
    {
        foreach ($query as $key => $value) {
            if (strtolower((string) $key) === 'paymentid') {
                return is_scalar($value) ? (string) $value : '';
            }
        }

        return '';
    }

    /**
     * The absolute Webhook V2 URL MyFatoorah POSTs to — the package webhook route
     * for this driver, built from the configured prefix so it tracks a custom
     * webhooks.prefix.
     */
    private function webhookUrl(): string
    {
        $prefix = trim((string) config('payments.webhooks.prefix', 'payments/webhook'), '/');

        return URL::to($prefix.'/myfatoorah');
    }

    /**
     * A shared inquiry (GetPaymentStatus) → the response Data node. Powers both
     * retrieve() (KeyType InvoiceId) and the return confirmation (KeyType PaymentId).
     *
     * @return array<string, mixed>
     */
    private function inquire(string $key, string $keyType): array
    {
        $envelope = $this->apiPost(
            '/v2/GetPaymentStatus',
            ['Key' => $key, 'KeyType' => $keyType],
            ['operation' => 'inquire', 'reference' => $key, 'key_type' => $keyType],
        );

        return $this->dataNode($envelope);
    }

    /**
     * The single HTTP choke point: POST JSON, map a non-2xx OR a 2xx with
     * IsSuccess !== true through the error mapper, else return the decoded envelope
     * (DESIGN §3.6). Transport / 5xx / 429 already became GatewayUnavailableException
     * inside SendsHttpRequests before this runs.
     *
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function apiPost(string $url, array $body, array $context): array
    {
        $response = $this->postJson($url, $body);

        if (! $response->successful()) {
            throw $this->errors->map($response->status(), $this->body($response), $context);
        }

        $envelope = $this->body($response);

        // Envelope discipline: a 2xx with IsSuccess !== true is an ERROR (DESIGN §3.6).
        if (($envelope['IsSuccess'] ?? null) !== true) {
            throw $this->errors->map($response->status(), $envelope, $context);
        }

        return $envelope;
    }

    /**
     * base URL + single-scheme Bearer auth + timeout (DESIGN §1). MyFatoorah is
     * one auth scheme for every call, so the token is attached here once (unlike
     * Paymob's per-call header swap). Every call still rides SendsHttpRequests.
     */
    protected function http(): PendingRequest
    {
        return Http::asJson()
            ->acceptJson()
            ->baseUrl($this->config->baseUrl)
            ->withToken($this->config->apiToken)
            ->timeout($this->config->timeout);
    }

    /**
     * The `Data` node of a decoded v2 envelope, or [] when absent/not an object.
     *
     * @param  array<string, mixed>  $envelope
     * @return array<string, mixed>
     */
    private function dataNode(array $envelope): array
    {
        $data = $envelope['Data'] ?? null;

        /** @var array<string, mixed> $data */
        $data = is_array($data) ? $data : [];

        return $data;
    }

    /**
     * The decoded JSON body of a response, or [] when the body is not a JSON object.
     *
     * @return array<string, mixed>
     */
    private function body(Response $response): array
    {
        /** @var mixed $json */
        $json = $response->json();

        if (! is_array($json)) {
            return [];
        }

        /** @var array<string, mixed> $json */
        return $json;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $string = is_scalar($value) ? (string) $value : '';

        return $string !== '' ? $string : null;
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
