<?php

declare(strict_types=1);

namespace Gulf\Payments\Contracts;

use Gulf\Payments\Data\ParamSchema;

/**
 * An OPTIONAL flow capability: "I can describe my own config params."
 *
 * This is a SEPARATE interface, deliberately NOT folded into PaymentFlow, so
 * every existing third-party flow keeps compiling — a flow opts in only when it
 * wants self-documenting, validated params. When a flow implements it,
 * Support\ConfigValidator validates that flow's configured 'params' against the
 * returned schema (unknown/disallowed keys are logged at debug, or fail hard
 * under config('payments.validation.strict_params')), and the payments:flows
 * command renders the schema next to the currently-configured values.
 */
interface DescribesParams
{
    /**
     * The parameter schema for this flow: the keys it understands, their allowed
     * values, defaults, and which are required.
     */
    public function describeParams(): ParamSchema;
}
