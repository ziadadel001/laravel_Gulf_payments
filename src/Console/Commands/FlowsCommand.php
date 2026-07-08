<?php

declare(strict_types=1);

namespace Gulf\Payments\Console\Commands;

use Gulf\Payments\GatewayManager;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;

/**
 * `php artisan payments:flows` (WAVE3_BRIEF item B) — a read-only
 * introspection command over config('payments.flows'): for each configured
 * flow it prints the gateway, strategy and currently-configured params, and,
 * when the resolved strategy class implements the optional
 * Contracts\DescribesParams interface (Opus's item, referenced here only by
 * FQCN string so this class never takes a hard compile-time dependency on
 * it), its declared param schema alongside the configured value.
 *
 * Network-free: it never resolves a gateway driver, only the flow strategy
 * class (to call describeParams(), if implemented).
 */
final class FlowsCommand extends Command
{
    /**
     * The optional interface flow strategies MAY implement. Checked by string
     * so this command compiles and runs correctly whether or not Opus's
     * DescribesParams contract has landed yet in the current tree.
     */
    private const DESCRIBES_PARAMS_INTERFACE = 'Gulf\\Payments\\Contracts\\DescribesParams';

    /** @var string */
    protected $signature = 'payments:flows
        {--flow= : Only show the named flow}
        {--json : Output a machine-readable JSON report}';

    /** @var string */
    protected $description = 'List configured payment flows, their params, and (when available) their param schema.';

    public function handle(ConfigRepository $config, GatewayManager $gateways, Container $container): int
    {
        $flowsConfig = $config->get('payments.flows', []);

        if (! is_array($flowsConfig)) {
            $flowsConfig = [];
        }

        $only = $this->option('flow');

        if (is_string($only) && $only !== '') {
            if (! isset($flowsConfig[$only])) {
                $this->components->error("No flow named [{$only}] is configured.");

                return self::FAILURE;
            }

            $flowsConfig = [$only => $flowsConfig[$only]];
        }

        if ($flowsConfig === []) {
            $this->components->warn('No flows are configured.');

            return self::SUCCESS;
        }

        $report = [];

        foreach ($flowsConfig as $name => $flowConfig) {
            $report[(string) $name] = $this->describeFlow((string) $name, is_array($flowConfig) ? $flowConfig : [], $gateways, $container);
        }

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->renderHuman($report);

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $flowConfig
     * @return array<string, mixed>
     */
    private function describeFlow(string $name, array $flowConfig, GatewayManager $gateways, Container $container): array
    {
        $strategyName = is_string($flowConfig['strategy'] ?? null) ? $flowConfig['strategy'] : null;
        $gatewayName = is_string($flowConfig['gateway'] ?? null) ? $flowConfig['gateway'] : null;
        $params = is_array($flowConfig['params'] ?? null) ? $flowConfig['params'] : [];

        $description = [
            'flow' => $name,
            'gateway' => $gatewayName,
            'strategy' => $strategyName,
            'configured_params' => $params,
            'schema' => null,
        ];

        if ($strategyName === null) {
            return $description;
        }

        $class = $gateways->flowClassFor($strategyName);

        if ($class === null || ! class_exists($class)) {
            return $description;
        }

        $description['schema'] = $this->describeParamsFor($class, $container);

        return $description;
    }

    /**
     * @param  class-string  $class
     * @return array<string, mixed>|null
     */
    private function describeParamsFor(string $class, Container $container): ?array
    {
        $interface = self::DESCRIBES_PARAMS_INTERFACE;

        if (! interface_exists($interface) || ! is_a($class, $interface, true)) {
            return null;
        }

        $flow = $this->instantiate($class, $container);

        if ($flow === null || ! method_exists($flow, 'describeParams')) {
            return null;
        }

        try {
            $schema = $flow->describeParams();
        } catch (\Throwable) {
            return null;
        }

        return $this->normalizeSchema($schema);
    }

    /**
     * Resolve $class via the container as a plain object, or null when
     * resolution fails. A dedicated helper with an explicit `?object` return
     * type so the caller never sees Container::make()'s broader inferred
     * return type.
     *
     * @param  class-string  $class
     */
    private function instantiate(string $class, Container $container): ?object
    {
        try {
            return $container->make($class);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Best-effort normalization of whatever shape Contracts\DescribesParams's
     * ParamSchema VO turns out to be: prefer toArray()/jsonSerialize() if
     * present, else fall back to the object's public properties.
     *
     * @return array<string, mixed>|null
     */
    private function normalizeSchema(mixed $schema): ?array
    {
        if (is_array($schema)) {
            return $schema;
        }

        if (! is_object($schema)) {
            return null;
        }

        if (method_exists($schema, 'toArray')) {
            $array = $schema->toArray();

            return is_array($array) ? $array : null;
        }

        if ($schema instanceof \JsonSerializable) {
            $array = $schema->jsonSerialize();

            return is_array($array) ? $array : null;
        }

        // Data\ParamSchema's own shape: an `all(): array<string, ParamSpec>`
        // reader — preferred over the raw property bag below since it is the
        // documented introspection accessor.
        if (method_exists($schema, 'all')) {
            $array = $schema->all();

            if (is_array($array)) {
                return $array;
            }
        }

        return get_object_vars($schema);
    }

    /**
     * @param  array<string, array<string, mixed>>  $report
     */
    private function renderHuman(array $report): void
    {
        foreach ($report as $name => $description) {
            $this->components->twoColumnDetail(
                "<fg=yellow>{$name}</>",
                sprintf('gateway=%s strategy=%s', $description['gateway'] ?? '-', $description['strategy'] ?? '-'),
            );

            foreach ($description['configured_params'] as $key => $value) {
                $this->line('    <fg=gray>param</> '.$key.' = '.$this->stringify($value));
            }

            if ($description['schema'] !== null) {
                $this->line('    <fg=gray>schema</> '.json_encode($description['schema'], JSON_UNESCAPED_SLASHES));
            }
        }
    }

    private function stringify(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value) || $value === null) {
            return (string) $value;
        }

        return (string) json_encode($value, JSON_UNESCAPED_SLASHES);
    }
}
