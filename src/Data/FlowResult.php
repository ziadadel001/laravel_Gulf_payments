<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

use Gulf\Payments\Enums\FlowResultType;
use Gulf\Payments\Enums\PaymentStatus;

/**
 * The normalized output of a flow's initiate()/advance().
 *
 * It embeds the single RedirectAction next-action shape and the amount-ledger
 * projection the state machine applies, plus the lossless raw GatewayResponse.
 */
final readonly class FlowResult
{
    public function __construct(
        public FlowResultType $type,
        public PaymentStatus $status,
        public ?string $gatewayReference = null,
        public ?RedirectAction $action = null,
        public ?Money $amountAuthorized = null,
        public ?Money $amountCaptured = null,
        public ?Money $amountRefunded = null,
        public GatewayResponse $raw = new GatewayResponse,
    ) {}

    public function requiresAction(): bool
    {
        return $this->type === FlowResultType::Redirect
            || $this->type === FlowResultType::ClientAction;
    }
}
