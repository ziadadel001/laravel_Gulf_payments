<?php

declare(strict_types=1);

namespace Gulf\Payments\Support;

use Gulf\Payments\Contracts\DescribesParams;
use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\PaymentFlow;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Exceptions\GatewayConfigurationException;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\GatewayManager;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Psr\Log\LoggerInterface;

/**
 * Boot-time, network-free validation of config('payments'):
 *  - every flow references a gateway that exists under 'gateways';
 *  - where a flow's strategy is registered AND its driver is resolvable, the
 *    flow's requiredCapabilities() are all supported by the driver.
 *
 * In M1 the flow strategy classes are not yet registered (they ship in M2), so
 * capability checks are SKIPPED for unregistered strategies (a debug notice is
 * logged). Driver resolution failures during validation are swallowed and
 * deferred to first-resolve — validation must never fatal a boot that is merely
 * missing credentials (e.g. during `payments:install`).
 */
final class ConfigValidator
{
    public function __construct(
        private readonly ConfigRepository $config,
        private readonly GatewayManager $gateways,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Validate the whole payments config. Throws GatewayConfigurationException
     * or UnsupportedCapability on a structural error the app can and should fix
     * at deploy time; softer/unresolvable concerns are logged and skipped.
     */
    public function validate(): void
    {
        /** @var array<string, mixed> $gateways */
        $gateways = (array) $this->config->get('payments.gateways', []);

        /** @var array<string, mixed> $flows */
        $flows = (array) $this->config->get('payments.flows', []);

        foreach ($flows as $flowName => $flow) {
            $flowName = (string) $flowName;
            $gatewayName = is_array($flow) ? ($flow['gateway'] ?? null) : null;

            if (! is_string($gatewayName) || $gatewayName === '') {
                throw GatewayConfigurationException::missingDriver($flowName);
            }

            if (! array_key_exists($gatewayName, $gateways)) {
                throw GatewayConfigurationException::undefinedGateway($gatewayName);
            }

            $flowArray = is_array($flow) ? $flow : [];
            $this->validateCapabilities($flowName, $gatewayName, $flowArray);
            $this->validateConnect($flowName, $gatewayName, $flowArray);
        }
    }

    /**
     * WAVE 4 (Connect charge models): when a flow is marked connect-capable (it
     * carries a 'connect' block), assert the resolved driver supports the matching
     * Capability (DirectCharge / DestinationCharge) — so a misconfigured
     * marketplace flow fails ON DEPLOY, not on the first split charge. The check is
     * pure capability METADATA: config carries no charge-model logic (the model is
     * chosen at RUNTIME by the ->directTo()/->onBehalfOf() builder verb); the
     * 'connect' block only declares which capability the flow will need.
     *
     * A 'connect' block with an explicit 'model' (direct|destination) checks just
     * that capability; an unspecified/other model requires BOTH (the flow may use
     * either verb at runtime). Driver unresolvable at boot (missing credentials/SDK)
     * defers to first-resolve, exactly like validateCapabilities.
     *
     * @param  array<string, mixed>  $flow
     */
    private function validateConnect(string $flowName, string $gatewayName, array $flow): void
    {
        $connect = $flow['connect'] ?? null;

        if (! is_array($connect)) {
            return;
        }

        $driver = $this->resolveDriverQuietly($gatewayName);

        if ($driver === null) {
            $this->logger->debug('payments: skipping connect capability check; driver unresolvable at boot', [
                'flow' => $flowName,
                'gateway' => $gatewayName,
            ]);

            return;
        }

        $model = is_string($connect['model'] ?? null) ? $connect['model'] : null;

        $required = match ($model) {
            'direct' => [Capability::DirectCharge],
            'destination' => [Capability::DestinationCharge],
            default => [Capability::DirectCharge, Capability::DestinationCharge],
        };

        foreach ($required as $capability) {
            if (! $driver->supports($capability)) {
                throw UnsupportedCapability::for($gatewayName, $capability);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $flow
     */
    private function validateCapabilities(string $flowName, string $gatewayName, array $flow): void
    {
        $strategy = $flow['strategy'] ?? null;

        if (! is_string($strategy) || $strategy === '') {
            return;
        }

        $class = $this->gateways->flowClassFor($strategy);

        if ($class === null || ! is_subclass_of($class, PaymentFlow::class)) {
            // Strategy not registered yet (M2 registers the concrete flows).
            $this->logger->debug('payments: skipping capability check for unregistered strategy', [
                'flow' => $flowName,
                'strategy' => $strategy,
            ]);

            return;
        }

        /** @var PaymentFlow $flowInstance */
        $flowInstance = app($class);

        // Wave 3: when the strategy self-describes its params (DescribesParams),
        // validate the configured params against the schema. This is pure config
        // (no driver needed), so it runs BEFORE the driver-resolvability guard.
        $this->validateParams($flowName, $flowInstance, $flow);

        $driver = $this->resolveDriverQuietly($gatewayName);

        if ($driver === null) {
            // Credentials/SDK not present at boot — defer to first resolve.
            $this->logger->debug('payments: skipping capability check; driver unresolvable at boot', [
                'flow' => $flowName,
                'gateway' => $gatewayName,
            ]);

            return;
        }

        foreach ($flowInstance->requiredCapabilities() as $capability) {
            if (! $driver->supports($capability)) {
                throw UnsupportedCapability::for($gatewayName, $capability);
            }
        }
    }

    /**
     * Wave 3: validate a flow's configured 'params' against the schema it
     * describes via DescribesParams. Unknown keys and disallowed values are
     * logged at debug by default; when config('payments.validation.strict_params')
     * is true they fail the boot with a GatewayConfigurationException so a typo'd
     * param is caught at deploy time rather than at the first customer charge. A
     * flow that does not implement DescribesParams is skipped entirely (BC).
     *
     * The strict flag is READ WITH A DEFAULT of false so this behaves correctly
     * even before the integrator adds the config key.
     *
     * @param  array<string, mixed>  $flowConfig
     */
    private function validateParams(string $flowName, PaymentFlow $flow, array $flowConfig): void
    {
        if (! $flow instanceof DescribesParams) {
            return;
        }

        $schema = $flow->describeParams();

        /** @var array<string, mixed> $params */
        $params = is_array($flowConfig['params'] ?? null) ? $flowConfig['params'] : [];

        $strict = (bool) $this->config->get('payments.validation.strict_params', false);

        foreach ($params as $key => $value) {
            $key = (string) $key;

            if (! $schema->has($key)) {
                $this->reportParamIssue($strict, $flowName, "unknown param [{$key}]");

                continue;
            }

            $spec = $schema->get($key);

            if ($spec !== null && $spec->allowed !== [] && ! in_array($value, $spec->allowed, true)) {
                $rendered = is_scalar($value) ? (string) $value : gettype($value);
                $this->reportParamIssue(
                    $strict,
                    $flowName,
                    "param [{$key}] has disallowed value [{$rendered}] (allowed: ".implode(', ', array_map(static fn ($v): string => (string) $v, $spec->allowed)).')',
                );
            }
        }

        foreach ($schema->all() as $key => $spec) {
            if ($spec->required && ! array_key_exists($key, $params)) {
                $this->reportParamIssue($strict, $flowName, "missing required param [{$key}]");
            }
        }
    }

    /**
     * Report a param problem: throw under strict mode, else log at debug.
     */
    private function reportParamIssue(bool $strict, string $flowName, string $message): void
    {
        if ($strict) {
            throw new GatewayConfigurationException(
                "payments: flow [{$flowName}] {$message} (validation.strict_params is on).",
                ['flow' => $flowName],
            );
        }

        $this->logger->debug("payments: flow [{$flowName}] {$message}.", ['flow' => $flowName]);
    }

    private function resolveDriverQuietly(string $gateway): ?GatewayDriver
    {
        try {
            return $this->gateways->gateway($gateway);
        } catch (\Throwable) {
            return null;
        }
    }
}
