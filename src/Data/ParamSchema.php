<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * A flow's self-describing parameter schema (Wave 3, DescribesParams).
 *
 * A ParamSchema is an ordered, immutable map of param key => ParamSpec. Flows
 * build one fluently:
 *
 *   ParamSchema::make()
 *       ->param('capture', 'string', ['automatic', 'manual'], default: 'automatic')
 *       ->param('sca', 'string', ['required', 'any'], default: 'required');
 *
 * Support\ConfigValidator consults it to validate a flow's configured params
 * (unknown/disallowed keys are logged at debug, or fail hard under
 * config('payments.validation.strict_params')), and the payments:flows command
 * renders it alongside the currently-configured values. It carries no behaviour
 * of its own — every method returns data or a NEW schema (never mutates).
 */
final readonly class ParamSchema
{
    /**
     * @param  array<string, ParamSpec>  $specs
     */
    public function __construct(public array $specs = []) {}

    /**
     * Start an empty schema.
     */
    public static function make(): self
    {
        return new self;
    }

    /**
     * Return a new schema with $key described. Immutable — the receiver is
     * unchanged.
     *
     * @param  list<scalar>  $allowed
     */
    public function param(string $key, string $type = 'string', array $allowed = [], mixed $default = null, bool $required = false): self
    {
        return new self(array_merge(
            $this->specs,
            [$key => new ParamSpec($key, $type, $allowed, $default, $required)],
        ));
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->specs);
    }

    public function get(string $key): ?ParamSpec
    {
        return $this->specs[$key] ?? null;
    }

    /**
     * @return list<string>
     */
    public function keys(): array
    {
        return array_keys($this->specs);
    }

    /**
     * The full key => ParamSpec map (introspection command / diagnostics).
     *
     * @return array<string, ParamSpec>
     */
    public function all(): array
    {
        return $this->specs;
    }
}
