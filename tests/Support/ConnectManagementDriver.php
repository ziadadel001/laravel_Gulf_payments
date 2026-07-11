<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\SupportsConnectedAccounts;
use Gulf\Payments\Data\AccountLink;
use Gulf\Payments\Data\AccountLinkRequest;
use Gulf\Payments\Data\ConnectAccountQuery;
use Gulf\Payments\Data\ConnectAccountRequest;
use Gulf\Payments\Data\ConnectAccountUpdate;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Enums\AccountLinkType;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Exceptions\WebhookSignatureException;

/**
 * A network-free driver implementing the OPTIONAL side-interface
 * Contracts\SupportsConnectedAccounts, so BOTH the Payments::connect() API path
 * and the /connect webhook ingress can be exercised without Stripe.
 *
 * Account CRUD ops default to a deterministic echo (an acct_ derived from the
 * request) and are programmable per op via program('createAccount'|'retrieveAccount'
 * |'updateAccount'|'deleteAccount'|'rejectAccount'|'listAccounts', GatewayResponse
 * |callable) so a test can model a charges&&payouts flip, a restricted account, or
 * a list page. parseConnectWebhook() returns whatever NormalizedEvent has been
 * queued via nextConnect() (or throws when failConnectSignature() is armed), so the
 * connect ingress tests fully control the acct-prefixed dedupe key.
 */
final class ConnectManagementDriver implements GatewayDriver, SupportsConnectedAccounts
{
    /** @var array<int, array{method: string, arg: mixed}> */
    public array $calls = [];

    /** @var array<string, GatewayResponse|callable> */
    private array $programmed = [];

    /** @var array<string, bool> */
    private array $unsupported = [];

    private ?NormalizedEvent $nextConnect = null;

    private bool $failConnectSignature = false;

    public function program(string $op, GatewayResponse|callable $value): self
    {
        $this->programmed[$op] = $value;

        return $this;
    }

    public function markUnsupported(Capability $capability): self
    {
        $this->unsupported[$capability->name] = true;

        return $this;
    }

    public function nextConnect(NormalizedEvent $event): self
    {
        $this->nextConnect = $event;
        $this->failConnectSignature = false;

        return $this;
    }

    public function failConnectSignature(): self
    {
        $this->failConnectSignature = true;

        return $this;
    }

    public function name(): string
    {
        return 'connectery';
    }

    public function supports(Capability $capability): bool
    {
        return ! ($this->unsupported[$capability->name] ?? false);
    }

    // --- GatewayDriver primitives (deterministic, network-free) --------------

    public function createIntent(FlowContext $ctx): GatewayResponse
    {
        return new GatewayResponse(
            gatewayReference: 'pi_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::Succeeded,
            amountCaptured: $ctx->amount,
            raw: ['prog' => true],
        );
    }

    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        return new GatewayResponse(status: PaymentStatus::Processing, raw: ['prog' => true]);
    }

    public function authorize(FlowContext $ctx): GatewayResponse
    {
        return new GatewayResponse(
            gatewayReference: 'pi_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::RequiresCapture,
            amountAuthorized: $ctx->amount,
            raw: ['prog' => true],
        );
    }

    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Succeeded, amountCaptured: $amount, raw: ['prog' => true]);
    }

    public function void(string $gatewayReference): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Canceled, raw: ['prog' => true]);
    }

    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Refunded, amountRefunded: $amount, raw: ['prog' => true]);
    }

    public function retrieve(string $gatewayReference): GatewayResponse
    {
        return new GatewayResponse(gatewayReference: $gatewayReference, status: PaymentStatus::Succeeded, raw: ['prog' => true]);
    }

    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        return null;
    }

    // --- SupportsConnectedAccounts -------------------------------------------

    public function createAccount(ConnectAccountRequest $request): GatewayResponse
    {
        $this->calls[] = ['method' => 'createAccount', 'arg' => $request];

        $programmed = $this->programmedResponse('createAccount', [$request]);

        if ($programmed !== null) {
            return $programmed;
        }

        $reference = 'acct_'.substr(md5($request->type->value.'|'.($request->email ?? '')), 0, 16);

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
        $this->calls[] = ['method' => 'retrieveAccount', 'arg' => $accountReference];

        $programmed = $this->programmedResponse('retrieveAccount', [$accountReference]);

        return $programmed ?? new GatewayResponse(
            gatewayReference: $accountReference,
            raw: ['id' => $accountReference, 'object' => 'account', 'type' => 'express'],
        );
    }

    public function updateAccount(string $accountReference, ConnectAccountUpdate $update): GatewayResponse
    {
        $this->calls[] = ['method' => 'updateAccount', 'arg' => $accountReference];

        $programmed = $this->programmedResponse('updateAccount', [$accountReference, $update]);

        return $programmed ?? new GatewayResponse(
            gatewayReference: $accountReference,
            raw: ['id' => $accountReference, 'object' => 'account', 'type' => 'express', 'metadata' => $update->metadata],
        );
    }

    public function deleteAccount(string $accountReference): GatewayResponse
    {
        $this->calls[] = ['method' => 'deleteAccount', 'arg' => $accountReference];

        $programmed = $this->programmedResponse('deleteAccount', [$accountReference]);

        return $programmed ?? new GatewayResponse(
            gatewayReference: $accountReference,
            raw: ['id' => $accountReference, 'object' => 'account', 'deleted' => true],
        );
    }

    public function rejectAccount(string $accountReference, string $reason): GatewayResponse
    {
        $this->calls[] = ['method' => 'rejectAccount', 'arg' => ['ref' => $accountReference, 'reason' => $reason]];

        $programmed = $this->programmedResponse('rejectAccount', [$accountReference, $reason]);

        return $programmed ?? new GatewayResponse(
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
        $this->calls[] = ['method' => 'listAccounts', 'arg' => $query];

        $programmed = $this->programmedResponse('listAccounts', [$query]);

        return $programmed ?? new GatewayResponse(raw: ['data' => [], 'has_more' => false]);
    }

    public function createAccountLink(AccountLinkRequest $request): AccountLink
    {
        $this->calls[] = ['method' => 'createAccountLink', 'arg' => $request];

        return new AccountLink(
            url: 'https://connect.test/setup/'.$request->accountReference,
            expiresAt: new \DateTimeImmutable('@1700003600'),
            type: $request->type,
        );
    }

    public function createLoginLink(string $accountReference): AccountLink
    {
        $this->calls[] = ['method' => 'createLoginLink', 'arg' => $accountReference];

        return new AccountLink(
            url: 'https://connect.test/login/'.$accountReference,
            expiresAt: null,
            type: AccountLinkType::AccountOnboarding,
        );
    }

    public function parseConnectWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        $this->calls[] = ['method' => 'parseConnectWebhook', 'arg' => $payload];

        if ($this->failConnectSignature) {
            throw new WebhookSignatureException('bad connect signature (test)');
        }

        return $this->nextConnect;
    }

    /**
     * @return int Count of calls to a given method name.
     */
    public function callCount(string $method): int
    {
        return count(array_filter($this->calls, static fn (array $c): bool => $c['method'] === $method));
    }

    /**
     * @param  array<int, mixed>  $args
     */
    private function programmedResponse(string $op, array $args): ?GatewayResponse
    {
        $programmed = $this->programmed[$op] ?? null;

        if ($programmed instanceof GatewayResponse) {
            return $programmed;
        }

        if (is_callable($programmed)) {
            $value = $programmed(...$args);

            return $value instanceof GatewayResponse ? $value : null;
        }

        return null;
    }
}
