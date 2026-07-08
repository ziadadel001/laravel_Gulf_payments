<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics;

/**
 * The three-level severity a DoctorRule reports (Diagnostics\DoctorResult).
 * Ordered by severity so a batch of results reduces to a single exit code:
 * Error > Warning > Ok.
 */
enum DoctorStatus: string
{
    case Ok = 'ok';
    case Warning = 'warning';
    case Error = 'error';

    /**
     * Higher wins when combining results across a run.
     */
    public function severity(): int
    {
        return match ($this) {
            self::Ok => 0,
            self::Warning => 1,
            self::Error => 2,
        };
    }
}
