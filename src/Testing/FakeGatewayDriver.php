<?php

declare(strict_types=1);

namespace Gulf\Payments\Testing;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\ManagesCustomers;
use Gulf\Payments\Contracts\SupportsConnectedAccounts;
use Gulf\Payments\Contracts\SupportsConnectedAccountScoping;
use Gulf\Payments\Contracts\SupportsPayouts;
use Gulf\Payments\Contracts\SupportsRefundManagement;
use Gulf\Payments\Contracts\SupportsSetupIntents;
use Gulf\Payments\Contracts\SupportsTransfers;
use Gulf\Payments\Data\AccountLink;
use Gulf\Payments\Data\AccountLinkRequest;
use Gulf\Payments\Data\ApplicationFeeQuery;
use Gulf\Payments\Data\ConnectAccountQuery;
use Gulf\Payments\Data\ConnectAccountRequest;
use Gulf\Payments\Data\ConnectAccountUpdate;
use Gulf\Payments\Data\ConnectContext;
use Gulf\Payments\Data\CustomerProfile;
use Gulf\Payments\Data\CustomerResult;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\PaymentMethodResult;
use Gulf\Payments\Data\PayoutQuery;
use Gulf\Payments\Data\RedirectAction;
use Gulf\Payments\Data\RefundDetail;
use Gulf\Payments\Data\RefundQuery;
use Gulf\Payments\Data\RefundRequest;
use Gulf\Payments\Data\TransferQuery;
use Gulf\Payments\Data\TransferRequest;
use Gulf\Payments\Enums\AccountLinkType;
use Gulf\Payments\Enums\ActionType;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\ChargeModel;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Enums\RefundReason;
use Gulf\Payments\Enums\RefundStatus;
use Gulf\Payments\Exceptions\PaymentDeclinedException;

/**
 * A network-free driver backing Payments::fake(). It returns deterministic,
 * successful responses for every primitive so a full flow (and the manager
 * operations) can run end-to-end without touching a real gateway.
 *
 * Each primitive can be PROGRAMMED with an explicit GatewayResponse or a Closure
 * (throwing, e.g. a PaymentDeclinedException, to exercise the decline path).
 */
final class FakeGatewayDriver implements GatewayDriver, ManagesCustomers, SupportsConnectedAccounts, SupportsConnectedAccountScoping, SupportsPayouts, SupportsRefundManagement, SupportsSetupIntents, SupportsTransfers
{
    /**
     * WAVE 5 (Money movement): in-memory transfer ledger keyed on the tr_ id so a
     * reverseTransfer() accumulates amount_reversed CUMULATIVELY across a
     * partial-then-full reversal (mirroring Stripe's Transfer.amount_reversed),
     * letting TransferSync derive the correct per-transition DELTA + TransferReversed
     * amount on the API path.
     *
     * @var array<string, array{amount: int, currency: string, reversed: int, obj: array<string, mixed>}>
     */
    private array $transferLedger = [];

    /**
     * WAVE 5: the LAST connected-account reference a payout op (create/list/retrieve)
     * was scoped to, recorded so a test can assert the acct-scoping the driver saw.
     * Null before any payout op.
     */
    public ?string $lastPayoutAccount = null;

    /**
     * Programmed responses per primitive: a GatewayResponse or a
     * callable(FlowContext|string, ?Money): GatewayResponse.
     *
     * @var array<string, GatewayResponse|callable>
     */
    private array $programmed = [];

    /**
     * A saved payment-method reference echoed back on createIntent so a
     * deposit_balance deposit records it (raw 'payment_method').
     */
    private ?string $savedPaymentMethod = 'pm_fake_saved';

    /**
     * WAVE 4 (Connect charge models): the last ConnectContext threaded through
     * createIntent()/authorize() via FlowContext.$connect, recorded so tests can
     * assert ->directTo()/->onBehalfOf()/->transferGroup() threading + the header
     * (a DIRECT charge also echoes its acct into the response raw['connect']).
     * Null when the charge carried no connect context (byte-identical no-connect).
     */
    public ?ConnectContext $lastConnect = null;

    /**
     * WAVE 4.1 (Ruling A): the ONE-SHOT connected-account scope armed via
     * forConnectedAccount(), CONSUMED (recorded into $lastScopedAccount and reset
     * to null) by the NEXT capture/void/refund/retrieve. Public so a test can
     * assert it is cleared to null after one op (one-shot semantics), and that an
     * exception during a scoped op still clears it.
     */
    public ?string $pendingConnectedAccount = null;

    /**
     * The connected-account scope the LAST consumed follow-up op (capture/void/
     * refund/retrieve) observed, recorded at consume time BEFORE the one-shot
     * clear — so a feature test can assert the header replay a DIRECT-charge
     * follow-up performed. Null when the op ran unscoped (no-connect/platform).
     */
    public ?string $lastScopedAccount = null;

    /**
     * An optional fixture-driven webhook parser (Wave 4, Testing\DriverConformanceTest).
     * Unprogrammed, parseWebhook() keeps its original behaviour (always null) —
     * this is purely additive so conformance-kit self-tests can exercise the
     * determinism / reference-round-trip assertions against this driver without
     * a real gateway.
     *
     * @var (callable(string, array<string, mixed>): ?NormalizedEvent)|null
     */
    private $webhookParser = null;

    /**
     * An optional factory for createRefund() (Wave 1). When unset, createRefund()
     * returns a deterministic succeeded RefundDetail echoing the request.
     *
     * @var (callable(RefundRequest): RefundDetail)|null
     */
    private $refundFactory = null;

    /**
     * An optional fixture-driven CONNECT webhook parser (Wave 3,
     * Testing\DriverConformanceTest). Unprogrammed, parseConnectWebhook() decodes
     * the JSON body and lifts connectedAccountId from the top-level 'account'.
     *
     * @var (callable(string, array<string, mixed>): ?NormalizedEvent)|null
     */
    private $connectWebhookParser = null;

    public function name(): string
    {
        return 'fake';
    }

    public function supports(Capability $capability): bool
    {
        return true;
    }

    /**
     * WAVE 4.1 (Ruling A) — arm the ONE-SHOT connected-account scope the NEXT
     * capture/void/refund/retrieve consumes then clears.
     */
    public function forConnectedAccount(?string $connectedAccountId): void
    {
        $this->pendingConnectedAccount = $connectedAccountId;
    }

    /**
     * Consume the one-shot scope: record what the op saw into $lastScopedAccount
     * and reset the pending scope to null, so the next op cannot inherit stale
     * scope. Called at the TOP of each follow-up primitive (before any programmed
     * throw), mirroring the Stripe driver's finally-reset.
     */
    private function consumeScope(): ?string
    {
        $acct = $this->pendingConnectedAccount;
        $this->lastScopedAccount = $acct;
        $this->pendingConnectedAccount = null;

        return $acct;
    }

    /**
     * Program a primitive's response. $response may be a GatewayResponse or a
     * callable that receives the primitive's arguments and returns one (or
     * throws to exercise the failure path).
     */
    public function program(string $primitive, GatewayResponse|callable $response): self
    {
        $this->programmed[$primitive] = $response;

        return $this;
    }

    public function withSavedPaymentMethod(?string $paymentMethod): self
    {
        $this->savedPaymentMethod = $paymentMethod;

        return $this;
    }

    /**
     * Program parseWebhook() with a fixture-driven resolver (Wave 4). Used by
     * Testing\DriverConformanceTest's Fake conformance self-test only — real
     * app tests keep relying on the default null (irrelevant/no event).
     *
     * @param  callable(string, array<string, mixed>): ?NormalizedEvent  $parser
     */
    public function programWebhook(callable $parser): self
    {
        $this->webhookParser = $parser;

        return $this;
    }

    /**
     * Preset: the next createIntent hard-declines with a PaymentDeclinedException
     * ('card_declined'), to exercise the decline path without touching a gateway.
     */
    public function declinedCard(): self
    {
        return $this->program('createIntent', static function (): GatewayResponse {
            throw new PaymentDeclinedException('card_declined', declineCode: 'card_declined');
        });
    }

    /**
     * Preset: the next createIntent returns a RequiresAction response carrying a
     * client-confirm next-action (the 3DS/SCA path), so a consumer can assert on
     * requiresAction()/clientSecret().
     */
    public function requiresAction3ds(string $clientSecret = 'pi_secret'): self
    {
        return $this->program('createIntent', static fn (FlowContext $ctx): GatewayResponse => new GatewayResponse(
            gatewayReference: 'pi_fake_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::RequiresAction,
            action: new RedirectAction(
                url: '',
                clientSecret: $clientSecret,
                type: ActionType::ClientConfirm,
            ),
            raw: ['fake' => true, 'requires_action' => true],
        ));
    }

    public function createIntent(FlowContext $ctx): GatewayResponse
    {
        $this->lastConnect = $ctx->connect;

        if ($programmed = $this->resolveProgrammed('createIntent', $ctx)) {
            return $programmed;
        }

        $raw = ['fake' => true];

        // Only echo a saved payment-method ref when the intent asked to save it
        // off-session (a deposit_balance deposit) — a plain pay-now does not.
        $savingOffSession = $ctx->offSession === true
            || ($ctx->gatewayOptions['setup_future_usage'] ?? null) === 'off_session';

        if ($savingOffSession && $this->savedPaymentMethod !== null) {
            $raw['payment_method'] = $this->savedPaymentMethod;
        }

        $raw = $this->echoConnect($raw, $ctx->connect);

        return new GatewayResponse(
            gatewayReference: 'pi_fake_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::Succeeded,
            amountCaptured: $ctx->amount,
            raw: $raw,
        );
    }

    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('createCheckoutSession', $ctx)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: 'cs_fake_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::Processing,
            action: new RedirectAction(url: 'https://fake.test/checkout'),
            raw: ['fake' => true],
        );
    }

    public function authorize(FlowContext $ctx): GatewayResponse
    {
        $this->lastConnect = $ctx->connect;

        if ($programmed = $this->resolveProgrammed('authorize', $ctx)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: 'pi_fake_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::RequiresCapture,
            amountAuthorized: $ctx->amount,
            raw: $this->echoConnect(['fake' => true], $ctx->connect),
        );
    }

    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        $this->consumeScope();

        if ($programmed = $this->resolveProgrammed('capture', $gatewayReference, $amount)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Succeeded,
            amountCaptured: $amount,
            raw: ['fake' => true],
        );
    }

    public function void(string $gatewayReference): GatewayResponse
    {
        $this->consumeScope();

        if ($programmed = $this->resolveProgrammed('void', $gatewayReference)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Canceled,
            raw: ['fake' => true],
        );
    }

    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        $this->consumeScope();

        if ($programmed = $this->resolveProgrammed('refund', $gatewayReference, $amount)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Refunded,
            amountRefunded: $amount,
            raw: ['fake' => true],
        );
    }

    public function retrieve(string $gatewayReference): GatewayResponse
    {
        $this->consumeScope();

        if ($programmed = $this->resolveProgrammed('retrieve', $gatewayReference)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Succeeded,
            raw: ['fake' => true],
        );
    }

    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        if ($this->webhookParser === null) {
            return null;
        }

        return ($this->webhookParser)($payload, $headers);
    }

    /**
     * Program createRefund()'s RefundDetail (Wave 1). Real app tests keep the
     * deterministic default; a test that needs a specific status/amount/failure
     * supplies its own factory.
     *
     * @param  callable(RefundRequest): RefundDetail  $factory
     */
    public function programRefund(callable $factory): self
    {
        $this->refundFactory = $factory;

        return $this;
    }

    public function createRefund(RefundRequest $request): RefundDetail
    {
        if ($this->refundFactory !== null) {
            return ($this->refundFactory)($request);
        }

        $target = $request->paymentIntentReference ?? $request->chargeReference ?? '';
        $reference = 're_fake_'.substr(md5($request->idempotencyKey.'|'.$target), 0, 16);

        return $this->fakeRefundDetail(
            reference: $reference,
            gatewayReference: $request->paymentIntentReference ?? $target,
            charge: $request->chargeReference,
            amount: $request->amount ?? Money::ofMinor(0, 'USD'),
            status: RefundStatus::Succeeded,
            reason: $request->reason,
            accountId: $request->accountId,
        );
    }

    public function retrieveRefund(string $refundReference, ?string $accountId = null): RefundDetail
    {
        return $this->fakeRefundDetail(
            reference: $refundReference,
            gatewayReference: 'pi_fake_'.substr(md5($refundReference), 0, 12),
            charge: null,
            amount: Money::ofMinor(0, 'USD'),
            status: RefundStatus::Succeeded,
            reason: null,
            accountId: $accountId,
        );
    }

    public function cancelRefund(string $refundReference, ?string $accountId = null): RefundDetail
    {
        return $this->fakeRefundDetail(
            reference: $refundReference,
            gatewayReference: 'pi_fake_'.substr(md5($refundReference), 0, 12),
            charge: null,
            amount: Money::ofMinor(0, 'USD'),
            status: RefundStatus::Canceled,
            reason: null,
            accountId: $accountId,
        );
    }

    public function listRefunds(RefundQuery $query): array
    {
        $gatewayReference = $query->paymentIntentReference ?? 'pi_fake_'.substr(md5($query->paymentUuid), 0, 12);

        return [
            $this->fakeRefundDetail(
                reference: 're_fake_'.substr(md5($query->paymentUuid), 0, 16),
                gatewayReference: $gatewayReference,
                charge: $query->chargeReference,
                amount: Money::ofMinor(0, 'USD'),
                status: RefundStatus::Succeeded,
                reason: null,
                accountId: $query->accountId,
            ),
        ];
    }

    private function fakeRefundDetail(
        string $reference,
        string $gatewayReference,
        ?string $charge,
        Money $amount,
        RefundStatus $status,
        ?RefundReason $reason,
        ?string $accountId,
    ): RefundDetail {
        return new RefundDetail(
            refundReference: $reference,
            gatewayReference: $gatewayReference,
            chargeReference: $charge,
            amount: $amount,
            status: $status,
            reason: $reason,
            failureReason: null,
            applicationFeeRefund: null,
            transferReversal: null,
            connectedAccountId: $accountId,
            raw: new GatewayResponse(
                gatewayReference: $gatewayReference,
                amountRefunded: $amount,
                raw: ['fake' => true, 'refund' => $reference],
            ),
        );
    }

    // --- v2.0.0 Wave 2: SetupIntents (SupportsSetupIntents) -------------------
    // Programmable via program('createSetupIntent'|'confirmSetupIntent'|
    // 'retrieveSetupIntent', ...) since they return GatewayResponse — so a test can
    // model a RequiresAction (3DS) or Processing seti_ and drive it via a webhook.

    public function createSetupIntent(FlowContext $context): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('createSetupIntent', $context)) {
            return $programmed;
        }

        $raw = ['fake' => true];
        if ($this->savedPaymentMethod !== null) {
            $raw['payment_method'] = $this->savedPaymentMethod;
        }

        return new GatewayResponse(
            gatewayReference: 'seti_fake_'.substr(md5($context->idempotencyKey), 0, 16),
            status: PaymentStatus::Succeeded,
            raw: $raw,
        );
    }

    public function confirmSetupIntent(string $setupIntentReference, ?string $paymentMethod = null): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('confirmSetupIntent', $setupIntentReference, $paymentMethod)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: $setupIntentReference,
            status: PaymentStatus::Succeeded,
            raw: ['fake' => true],
        );
    }

    public function retrieveSetupIntent(string $setupIntentReference): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('retrieveSetupIntent', $setupIntentReference)) {
            return $programmed;
        }

        $raw = ['fake' => true];
        if ($this->savedPaymentMethod !== null) {
            $raw['payment_method'] = $this->savedPaymentMethod;
        }

        return new GatewayResponse(
            gatewayReference: $setupIntentReference,
            status: PaymentStatus::Succeeded,
            raw: $raw,
        );
    }

    // --- v2.0.0 Wave 2: the customer surface (ManagesCustomers) ---------------
    // Deterministic echoes so a full customer/vault flow runs network-free. Card
    // details echo a canonical visa 4242 so retrievePaymentMethod/attach exercise
    // the vault card-column population that closes the v1 vault-null caveat.

    public function createCustomer(CustomerProfile $profile, ?string $connectedAccountId = null): CustomerResult
    {
        $reference = 'cus_fake_'.substr(md5(($profile->email ?? '').'|'.($profile->name ?? '').'|'.($this->profileKey($profile))), 0, 16);

        return new CustomerResult(
            reference: $reference,
            email: $profile->email,
            name: $profile->name,
            phone: $profile->phone,
            defaultPaymentMethod: $profile->defaultPaymentMethod,
            deleted: false,
            raw: ['fake' => true, 'id' => $reference],
        );
    }

    public function retrieveCustomer(string $customerReference, ?string $connectedAccountId = null): CustomerResult
    {
        return new CustomerResult(reference: $customerReference, raw: ['fake' => true, 'id' => $customerReference]);
    }

    public function updateCustomer(string $customerReference, CustomerProfile $profile, ?string $connectedAccountId = null): CustomerResult
    {
        return new CustomerResult(
            reference: $customerReference,
            email: $profile->email,
            name: $profile->name,
            phone: $profile->phone,
            defaultPaymentMethod: $profile->defaultPaymentMethod,
            raw: ['fake' => true, 'id' => $customerReference],
        );
    }

    public function deleteCustomer(string $customerReference, ?string $connectedAccountId = null): CustomerResult
    {
        return new CustomerResult(reference: $customerReference, deleted: true, raw: ['fake' => true, 'id' => $customerReference, 'deleted' => true]);
    }

    public function listCustomers(array $filters, ?string $startingAfter = null, int $limit = 20, ?string $connectedAccountId = null): array
    {
        return ['data' => [], 'hasMore' => false];
    }

    public function searchCustomers(string $query, ?string $page = null, int $limit = 20, ?string $connectedAccountId = null): array
    {
        return ['data' => [], 'nextPage' => null];
    }

    public function attachPaymentMethod(string $customerReference, string $paymentMethodReference, ?string $connectedAccountId = null): PaymentMethodResult
    {
        return $this->fakeCardResult($paymentMethodReference, $customerReference);
    }

    public function detachPaymentMethod(string $paymentMethodReference, ?string $connectedAccountId = null): PaymentMethodResult
    {
        return $this->fakeCardResult($paymentMethodReference, null);
    }

    public function listPaymentMethods(string $customerReference, ?string $type = 'card', ?string $connectedAccountId = null): array
    {
        return [$this->fakeCardResult('pm_fake_'.substr(md5($customerReference), 0, 12), $customerReference)];
    }

    public function retrievePaymentMethod(string $paymentMethodReference, ?string $connectedAccountId = null): PaymentMethodResult
    {
        return $this->fakeCardResult($paymentMethodReference, null);
    }

    public function setDefaultPaymentMethod(string $customerReference, string $paymentMethodReference, ?string $connectedAccountId = null): CustomerResult
    {
        return new CustomerResult(
            reference: $customerReference,
            defaultPaymentMethod: $paymentMethodReference,
            raw: ['fake' => true, 'id' => $customerReference],
        );
    }

    /**
     * A canonical fake card PaymentMethodResult (visa 4242) so the vault card
     * columns get populated on attach/retrieve/list.
     */
    private function fakeCardResult(string $reference, ?string $customerReference): PaymentMethodResult
    {
        return new PaymentMethodResult(
            reference: $reference,
            type: 'card',
            brand: 'visa',
            last4: '4242',
            expMonth: 12,
            expYear: 2030,
            fingerprint: 'fp_fake_'.substr(md5($reference), 0, 10),
            customerReference: $customerReference,
            raw: ['fake' => true, 'id' => $reference],
        );
    }

    private function profileKey(CustomerProfile $profile): string
    {
        $key = $profile->metadata['pkg_idem'] ?? null;

        return is_string($key) ? $key : '';
    }

    // --- v2.0.0 Wave 3: connected accounts (SupportsConnectedAccounts) ---------
    // Deterministic echoes so a full connect flow runs network-free; every account
    // op is programmable via program('createAccount'|'retrieveAccount'|... , ...)
    // so a test can model a charges&&payouts flip or a restricted account.

    public function createAccount(ConnectAccountRequest $request): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('createAccount', $request)) {
            return $programmed;
        }

        $reference = 'acct_fake_'.substr(md5($request->type->value.'|'.($request->email ?? '').'|'.($request->country ?? '')), 0, 16);

        return new GatewayResponse(
            gatewayReference: $reference,
            raw: [
                'id' => $reference,
                'object' => 'account',
                'type' => $request->type->value,
                'charges_enabled' => false,
                'payouts_enabled' => false,
                'details_submitted' => false,
                'requirements' => [],
                'metadata' => $request->metadata,
            ],
        );
    }

    public function retrieveAccount(string $accountReference): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('retrieveAccount', $accountReference)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: $accountReference,
            raw: ['id' => $accountReference, 'object' => 'account', 'type' => 'express'],
        );
    }

    public function updateAccount(string $accountReference, ConnectAccountUpdate $update): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('updateAccount', $accountReference, $update)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: $accountReference,
            raw: ['id' => $accountReference, 'object' => 'account', 'type' => 'express', 'metadata' => $update->metadata],
        );
    }

    public function deleteAccount(string $accountReference): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('deleteAccount', $accountReference)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: $accountReference,
            raw: ['id' => $accountReference, 'object' => 'account', 'deleted' => true],
        );
    }

    public function rejectAccount(string $accountReference, string $reason): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('rejectAccount', $accountReference, $reason)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: $accountReference,
            raw: [
                'id' => $accountReference,
                'object' => 'account',
                'charges_enabled' => false,
                'payouts_enabled' => false,
                'requirements' => ['disabled_reason' => 'rejected.'.$reason],
            ],
        );
    }

    public function listAccounts(ConnectAccountQuery $query): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('listAccounts', $query)) {
            return $programmed;
        }

        return new GatewayResponse(raw: ['data' => [], 'has_more' => false]);
    }

    public function createAccountLink(AccountLinkRequest $request): AccountLink
    {
        return new AccountLink(
            url: 'https://connect.fake.test/setup/'.$request->accountReference,
            expiresAt: new \DateTimeImmutable('@1700003600'),
            type: $request->type,
        );
    }

    public function createLoginLink(string $accountReference): AccountLink
    {
        return new AccountLink(
            url: 'https://connect.fake.test/login/'.$accountReference,
            expiresAt: null,
            type: AccountLinkType::AccountOnboarding,
        );
    }

    /**
     * Program parseConnectWebhook() with a fixture-driven resolver (Wave 3). Used
     * by Testing\DriverConformanceTest's connect round-trip; unprogrammed the
     * default below lifts connectedAccountId from the payload's top-level 'account'.
     *
     * @param  callable(string, array<string, mixed>): ?NormalizedEvent  $parser
     */
    public function programConnectWebhook(callable $parser): self
    {
        $this->connectWebhookParser = $parser;

        return $this;
    }

    public function parseConnectWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        if ($this->connectWebhookParser !== null) {
            return ($this->connectWebhookParser)($payload, $headers);
        }

        $decoded = json_decode($payload, true);

        if (! is_array($decoded)) {
            return null;
        }

        $account = is_string($decoded['account'] ?? null) && $decoded['account'] !== '' ? $decoded['account'] : null;

        /** @var array<string, mixed> $object */
        $object = is_array($decoded['data']['object'] ?? null) ? $decoded['data']['object'] : [];
        $reference = $account ?? (is_string($object['id'] ?? null) ? $object['id'] : null);

        if ($reference === null || $reference === '') {
            return null;
        }

        /** @var array<string, mixed> $decoded */
        return new NormalizedEvent(
            eventId: is_string($decoded['id'] ?? null) ? $decoded['id'] : 'evt_fake_connect',
            type: is_string($decoded['type'] ?? null) ? $decoded['type'] : 'account.updated',
            gatewayReference: $reference,
            status: PaymentStatus::Processing,
            occurredAt: new \DateTimeImmutable('@1700000000'),
            raw: $decoded,
            connectedAccountId: $account,
        );
    }

    // --- v2.0.0 Wave 5: transfers (SupportsTransfers) -------------------------
    // Deterministic + programmable via program('createTransfer'|'reverseTransfer'|
    // 'retrieveTransfer'|'listTransfers', ...). createTransfer echoes a tr_ shaped
    // like Stripe's Transfer object; reverseTransfer accumulates amount_reversed in
    // the in-memory ledger so partial-then-full reversal accounting is exact.

    public function createTransfer(TransferRequest $request): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('createTransfer', $request)) {
            return $programmed;
        }

        $reference = 'tr_fake_'.substr(md5(
            $request->destinationAccount.'|'.($request->sourceTransaction ?? '').'|'.($request->transferGroup ?? '').'|'.$request->amount->minorUnits().'|'.$request->currency
        ), 0, 16);

        $object = [
            'id' => $reference,
            'object' => 'transfer',
            'amount' => $request->amount->minorUnits(),
            'currency' => strtolower($request->currency),
            'amount_reversed' => 0,
            'destination' => $request->destinationAccount,
            'transfer_group' => $request->transferGroup,
            'source_transaction' => $request->sourceTransaction,
            'metadata' => $request->metadata,
        ];

        $this->transferLedger[$reference] = [
            'amount' => $request->amount->minorUnits(),
            'currency' => $request->currency,
            'reversed' => 0,
            'obj' => $object,
        ];

        return new GatewayResponse(gatewayReference: $reference, raw: $object);
    }

    public function reverseTransfer(string $transferRef, ?Money $amount = null): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('reverseTransfer', $transferRef, $amount)) {
            return $programmed;
        }

        $entry = $this->transferLedger[$transferRef] ?? [
            'amount' => $amount?->minorUnits() ?? 0,
            'currency' => $amount?->currency() ?? 'USD',
            'reversed' => 0,
            'obj' => ['id' => $transferRef, 'object' => 'transfer', 'currency' => strtolower($amount?->currency() ?? 'USD')],
        ];

        $delta = $amount?->minorUnits() ?? max(0, $entry['amount'] - $entry['reversed']);
        $entry['reversed'] += $delta;

        $object = $entry['obj'];
        $object['amount'] = $entry['amount'];
        $object['amount_reversed'] = $entry['reversed'];
        $entry['obj'] = $object;

        $this->transferLedger[$transferRef] = $entry;

        return new GatewayResponse(gatewayReference: $transferRef, raw: $object);
    }

    public function retrieveTransfer(string $transferRef): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('retrieveTransfer', $transferRef)) {
            return $programmed;
        }

        $object = $this->transferLedger[$transferRef]['obj'] ?? ['id' => $transferRef, 'object' => 'transfer'];

        return new GatewayResponse(gatewayReference: $transferRef, raw: $object);
    }

    public function listTransfers(TransferQuery $query): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('listTransfers', $query)) {
            return $programmed;
        }

        $data = array_values(array_map(
            static fn (array $entry): array => $entry['obj'],
            $this->transferLedger,
        ));

        return new GatewayResponse(raw: ['data' => $data, 'has_more' => false]);
    }

    // --- v2.0.0 Wave 5: payouts + application-fee refunds (SupportsPayouts) ----
    // Deterministic + programmable. Each payout op records the acct it was scoped
    // to in $lastPayoutAccount so a test can assert acct-scoping; refundApplicationFee
    // echoes an fr_ carrying the parent fee_ + the refunded amount.

    public function createPayout(string $connectedAccountRef, Money $amount): GatewayResponse
    {
        $this->lastPayoutAccount = $connectedAccountRef;

        if ($programmed = $this->resolveProgrammed('createPayout', $connectedAccountRef, $amount)) {
            return $programmed;
        }

        $reference = 'po_fake_'.substr(md5($connectedAccountRef.'|'.$amount->minorUnits().'|'.$amount->currency()), 0, 16);

        return new GatewayResponse(
            gatewayReference: $reference,
            raw: [
                'id' => $reference,
                'object' => 'payout',
                'amount' => $amount->minorUnits(),
                'currency' => strtolower($amount->currency()),
                'status' => 'pending',
                'connected_account' => $connectedAccountRef,
            ],
        );
    }

    public function listPayouts(string $connectedAccountRef, PayoutQuery $query): GatewayResponse
    {
        $this->lastPayoutAccount = $connectedAccountRef;

        if ($programmed = $this->resolveProgrammed('listPayouts', $connectedAccountRef, $query)) {
            return $programmed;
        }

        return new GatewayResponse(raw: ['data' => [], 'has_more' => false]);
    }

    public function retrievePayout(string $connectedAccountRef, string $payoutRef): GatewayResponse
    {
        $this->lastPayoutAccount = $connectedAccountRef;

        if ($programmed = $this->resolveProgrammed('retrievePayout', $connectedAccountRef, $payoutRef)) {
            return $programmed;
        }

        return new GatewayResponse(
            gatewayReference: $payoutRef,
            raw: [
                'id' => $payoutRef,
                'object' => 'payout',
                'amount' => 0,
                'currency' => 'usd',
                'status' => 'paid',
                'connected_account' => $connectedAccountRef,
            ],
        );
    }

    public function refundApplicationFee(string $applicationFeeRef, ?Money $amount = null): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('refundApplicationFee', $applicationFeeRef, $amount)) {
            return $programmed;
        }

        $money = $amount ?? Money::ofMinor(0, 'USD');
        $reference = 'fr_fake_'.substr(md5($applicationFeeRef.'|'.$money->minorUnits()), 0, 16);

        return new GatewayResponse(
            gatewayReference: $reference,
            raw: [
                'id' => $reference,
                'object' => 'fee_refund',
                'fee' => $applicationFeeRef,
                'amount' => $money->minorUnits(),
                'currency' => strtolower($money->currency()),
            ],
        );
    }

    public function listApplicationFees(ApplicationFeeQuery $query): GatewayResponse
    {
        if ($programmed = $this->resolveProgrammed('listApplicationFees', $query)) {
            return $programmed;
        }

        return new GatewayResponse(raw: ['data' => [], 'has_more' => false]);
    }

    /**
     * WAVE 4: mirror the threaded ConnectContext into a response's raw payload so a
     * manager/feature test can assert the charge model + params + header the driver
     * saw (directTo/onBehalfOf/transferGroup). A no-connect charge leaves the raw
     * byte-identical.
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function echoConnect(array $raw, ?ConnectContext $connect): array
    {
        if ($connect === null) {
            return $raw;
        }

        $raw['connect'] = [
            'model' => $connect->model->value,
            'account' => $connect->accountId,
            'application_fee' => $connect->applicationFee?->minorUnits(),
            'on_behalf_of' => $connect->onBehalfOf,
            'transfer_amount' => $connect->transferAmount?->minorUnits(),
            'transfer_group' => $connect->transferGroup,
            // DIRECT charges ride the Stripe-Account header (the pi_ lives on the
            // connected account); DESTINATION/SEPARATE send NO header.
            'header_account' => $connect->model === ChargeModel::Direct ? $connect->accountId : null,
        ];

        return $raw;
    }

    /**
     * Resolve a programmed response for $primitive, invoking a callable form with
     * the given arguments. Returns null when nothing is programmed.
     */
    private function resolveProgrammed(string $primitive, mixed ...$args): ?GatewayResponse
    {
        if (! isset($this->programmed[$primitive])) {
            return null;
        }

        $programmed = $this->programmed[$primitive];

        if ($programmed instanceof GatewayResponse) {
            return $programmed;
        }

        return $programmed(...$args);
    }
}
