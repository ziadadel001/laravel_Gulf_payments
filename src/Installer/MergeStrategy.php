<?php

declare(strict_types=1);

namespace Gulf\Payments\Installer;

/**
 * How a published stub reconciles with an already-present destination file
 * (SPEC §7.1). The installer honours these so a re-run is idempotent.
 */
enum MergeStrategy
{
    /**
     * Write the stub only when the destination does not yet exist; otherwise
     * leave the existing file untouched (used for opt-in controllers a team may
     * have customised).
     */
    case SkipIfExists;

    /**
     * Append the stub's body inside an idempotent marker block; a second run
     * detects the marker and does nothing (used for route fragments).
     */
    case AppendMarkers;

    /**
     * Always (re)write the destination from the stub.
     */
    case Overwrite;
}
