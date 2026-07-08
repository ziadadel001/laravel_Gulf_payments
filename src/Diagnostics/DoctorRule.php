<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics;

/**
 * A single, network-free `payments:doctor` check.
 *
 * Implementations MUST NOT throw for an EXPECTED failure state (a missing
 * table, an empty secret, ...) — report it as a Warning/Error DoctorResult
 * instead so the command can render a full report in one pass. An uncaught
 * exception is still tolerated by the command (it is converted into a failing
 * DoctorResult for that rule's key), but that path exists as a safety net,
 * not the intended way to signal a problem.
 */
interface DoctorRule
{
    /**
     * A stable, unique-within-a-run machine key, e.g. "webhook_secret".
     */
    public function key(): string;

    public function run(DoctorContext $context): DoctorResult;
}
