<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

/**
 * The per-key rule inside a ParamSchema (Wave 3, DescribesParams).
 *
 * A flow describes each of its config 'params' keys with one of these:
 *  - $type          a human/machine type label ('string', 'bool', 'int', ...);
 *  - $allowed       the closed set of permitted values (empty = any value);
 *  - $default       the value the flow assumes when the key is omitted;
 *  - $required      whether the key MUST be present in the flow's config.
 *
 * It is a pure, immutable description — the validator (Support\ConfigValidator)
 * and the payments:flows introspection command read it; it carries no behaviour.
 */
final readonly class ParamSpec
{
    /**
     * @param  list<scalar>  $allowed
     */
    public function __construct(
        public string $key,
        public string $type = 'string',
        public array $allowed = [],
        public mixed $default = null,
        public bool $required = false,
    ) {}
}
