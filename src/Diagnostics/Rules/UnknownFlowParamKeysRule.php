<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics\Rules;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;

/**
 * Flags a likely typo under flows.*.params: a key that is not part of the
 * known param vocabulary for that flow's SHIPPED strategy (ADDENDUM §2). A
 * flow using an unrecognized/custom strategy is skipped entirely — its
 * params are opaque to this rule by design (the escape hatch is meant to be
 * free-form).
 */
final class UnknownFlowParamKeysRule implements DoctorRule
{
    /**
     * @var array<string, list<string>>
     */
    private const KNOWN_PARAMS = [
        'payment_intent' => ['capture', 'confirmation', 'sca', 'gateway_options'],
        'authorize_capture' => ['capture', 'hold_for', 'on_expiry', 'gateway_options'],
        'deposit_balance' => ['deposit', 'balance', 'settle', 'off_session', 'gateway_options'],
    ];

    public function key(): string
    {
        return 'flow_param_keys';
    }

    public function run(DoctorContext $context): DoctorResult
    {
        /** @var array<string, mixed> $flows */
        $flows = (array) $context->config->get('payments.flows', []);

        $unknown = [];

        foreach ($flows as $flowName => $flow) {
            if (! is_array($flow)) {
                continue;
            }

            $strategy = $flow['strategy'] ?? null;

            if (! is_string($strategy) || ! isset(self::KNOWN_PARAMS[$strategy])) {
                continue;
            }

            $allowed = self::KNOWN_PARAMS[$strategy];
            $params = is_array($flow['params'] ?? null) ? $flow['params'] : [];

            foreach (array_keys($params) as $paramKey) {
                if (! in_array($paramKey, $allowed, true)) {
                    $unknown[] = "{$flowName}.params.{$paramKey}";
                }
            }
        }

        if ($unknown !== []) {
            return DoctorResult::warning(
                $this->key(),
                'Unrecognized flow param keys (possible typo): '.implode(', ', $unknown).'.',
                ['unknown' => $unknown],
            );
        }

        return DoctorResult::ok($this->key(), 'No unrecognized flow param keys found.');
    }
}
