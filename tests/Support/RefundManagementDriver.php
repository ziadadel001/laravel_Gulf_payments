<?php

declare(strict_types=1);

namespace Gulf\Payments\Tests\Support;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\SupportsRefundManagement;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\Money;
use Gulf\Payments\Data\NormalizedEvent;
use Gulf\Payments\Data\RefundDetail;
use Gulf\Payments\Data\RefundQuery;
use Gulf\Payments\Data\RefundRequest;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Enums\RefundStatus;

/**
 * A network-free driver that ALSO implements the OPUS-A side-interface
 * Contracts\SupportsRefundManagement, so the Payments::refunds() enriched path
 * can be exercised without Stripe. Mirrors ProgrammableDriver's ergonomics.
 *
 * Refund-management ops default to a deterministic echo: createRefund mints a
 * re_ from the request's idempotency key and echoes the requested amount +
 * reference as a `succeeded` RefundDetail, so distinct intended refunds (distinct
 * uuid7 keys) get distinct re_ ids automatically. A test can program any op with
 * an explicit RefundDetail / array / Closure to model requires_action, failure,
 * cancellation, or a gateway listing.
 *
 * The retrieveRefund/cancelRefund signatures carry a trailing optional
 * ?string $accountId so this double is compatible with the interface whether
 * OPUS-A declares the 1-arg (brief) or 2-arg (design) form.
 */
final class RefundManagementDriver implements GatewayDriver, SupportsRefundManagement
{
    /** @var array<int, array{method: string, arg: mixed}> */
    public array $calls = [];

    /** @var array<string, mixed> */
    private array $programmed = [];

    /** @var array<string, bool> */
    private array $unsupported = [];

    public function program(string $op, mixed $value): self
    {
        $this->programmed[$op] = $value;

        return $this;
    }

    public function markUnsupported(Capability $capability): self
    {
        $this->unsupported[$capability->name] = true;

        return $this;
    }

    public function name(): string
    {
        return 'refmgmt';
    }

    public function supports(Capability $capability): bool
    {
        return ! ($this->unsupported[$capability->name] ?? false);
    }

    // --- GatewayDriver primitives (deterministic, network-free) --------------

    public function createIntent(FlowContext $ctx): GatewayResponse
    {
        $this->calls[] = ['method' => 'createIntent', 'arg' => $ctx];

        $programmed = $this->programmedResponse('createIntent', [$ctx]);

        return $programmed instanceof GatewayResponse ? $programmed : new GatewayResponse(
            gatewayReference: 'pi_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::Succeeded,
            amountCaptured: $ctx->amount,
            raw: ['prog' => true],
        );
    }

    public function createCheckoutSession(FlowContext $ctx): GatewayResponse
    {
        $this->calls[] = ['method' => 'createCheckoutSession', 'arg' => $ctx];

        return new GatewayResponse(
            gatewayReference: 'cs_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::Processing,
            raw: ['prog' => true],
        );
    }

    public function authorize(FlowContext $ctx): GatewayResponse
    {
        $this->calls[] = ['method' => 'authorize', 'arg' => $ctx];

        return new GatewayResponse(
            gatewayReference: 'pi_'.substr(md5($ctx->idempotencyKey), 0, 16),
            status: PaymentStatus::RequiresCapture,
            amountAuthorized: $ctx->amount,
            raw: ['prog' => true],
        );
    }

    public function capture(string $gatewayReference, ?Money $amount = null): GatewayResponse
    {
        $this->calls[] = ['method' => 'capture', 'arg' => $gatewayReference];

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Succeeded,
            amountCaptured: $amount,
            raw: ['prog' => true],
        );
    }

    public function void(string $gatewayReference): GatewayResponse
    {
        $this->calls[] = ['method' => 'void', 'arg' => $gatewayReference];

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Canceled,
            raw: ['prog' => true],
        );
    }

    public function refund(string $gatewayReference, ?Money $amount = null, ?string $reason = null): GatewayResponse
    {
        $this->calls[] = ['method' => 'refund', 'arg' => $gatewayReference];

        $programmed = $this->programmedResponse('refund', [$gatewayReference, $amount, $reason]);

        return $programmed instanceof GatewayResponse ? $programmed : new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Refunded,
            amountRefunded: $amount,
            raw: ['id' => 're_'.substr(md5($gatewayReference.($amount?->minorUnits() ?? 'full')), 0, 16), 'status' => 'succeeded'],
        );
    }

    public function retrieve(string $gatewayReference): GatewayResponse
    {
        $this->calls[] = ['method' => 'retrieve', 'arg' => $gatewayReference];

        return new GatewayResponse(
            gatewayReference: $gatewayReference,
            status: PaymentStatus::Succeeded,
            raw: ['prog' => true],
        );
    }

    public function parseWebhook(string $payload, array $headers): ?NormalizedEvent
    {
        return null;
    }

    // --- SupportsRefundManagement -------------------------------------------

    public function createRefund(RefundRequest $request): RefundDetail
    {
        $this->calls[] = ['method' => 'createRefund', 'arg' => $request];

        $programmed = $this->programmedDetail('createRefund', [$request]);

        if ($programmed instanceof RefundDetail) {
            return $programmed;
        }

        $currency = $request->amount?->currency() ?? 'USD';
        $amount = $request->amount ?? Money::ofMinor(0, $currency);

        return new RefundDetail(
            refundReference: 're_'.substr(md5($request->idempotencyKey), 0, 20),
            gatewayReference: (string) ($request->paymentIntentReference ?? ''),
            chargeReference: $request->chargeReference,
            amount: $amount,
            status: RefundStatus::Succeeded,
            reason: $request->reason,
            failureReason: null,
            applicationFeeRefund: $request->refundApplicationFee ? 'fr_'.substr(md5($request->idempotencyKey), 0, 12) : null,
            transferReversal: $request->reverseTransfer ? 'trr_'.substr(md5($request->idempotencyKey), 0, 12) : null,
            connectedAccountId: $request->accountId,
            raw: new GatewayResponse(raw: ['id' => 're_'.substr(md5($request->idempotencyKey), 0, 20)]),
        );
    }

    public function retrieveRefund(string $refundReference, ?string $accountId = null): RefundDetail
    {
        $this->calls[] = ['method' => 'retrieveRefund', 'arg' => $refundReference];

        $programmed = $this->programmedDetail('retrieveRefund', [$refundReference, $accountId]);

        return $programmed instanceof RefundDetail ? $programmed : new RefundDetail(
            refundReference: $refundReference,
            gatewayReference: '',
            chargeReference: null,
            amount: Money::ofMinor(0, 'USD'),
            status: RefundStatus::Succeeded,
            reason: null,
            failureReason: null,
            applicationFeeRefund: null,
            transferReversal: null,
            connectedAccountId: $accountId,
        );
    }

    public function cancelRefund(string $refundReference, ?string $accountId = null): RefundDetail
    {
        $this->calls[] = ['method' => 'cancelRefund', 'arg' => $refundReference];

        $programmed = $this->programmedDetail('cancelRefund', [$refundReference, $accountId]);

        return $programmed instanceof RefundDetail ? $programmed : new RefundDetail(
            refundReference: $refundReference,
            gatewayReference: '',
            chargeReference: null,
            amount: Money::ofMinor(0, 'USD'),
            status: RefundStatus::Canceled,
            reason: null,
            failureReason: null,
            applicationFeeRefund: null,
            transferReversal: null,
            connectedAccountId: $accountId,
        );
    }

    /**
     * @return array<int, RefundDetail>
     */
    public function listRefunds(RefundQuery $query): array
    {
        $this->calls[] = ['method' => 'listRefunds', 'arg' => $query];

        $programmed = $this->programmed['listRefunds'] ?? null;

        if (is_callable($programmed)) {
            /** @var array<int, RefundDetail> $result */
            $result = $programmed($query);

            return $result;
        }

        if (is_array($programmed)) {
            /** @var array<int, RefundDetail> $programmed */
            return $programmed;
        }

        return [];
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

    /**
     * @param  array<int, mixed>  $args
     */
    private function programmedDetail(string $op, array $args): ?RefundDetail
    {
        $programmed = $this->programmed[$op] ?? null;

        if ($programmed instanceof RefundDetail) {
            return $programmed;
        }

        if (is_callable($programmed)) {
            $value = $programmed(...$args);

            return $value instanceof RefundDetail ? $value : null;
        }

        return null;
    }
}
