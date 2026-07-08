<?php

declare(strict_types=1);

namespace Gulf\Payments\Installer;

/**
 * The outcome of an Installable::install() (SPEC §7.1).
 *
 * Mutable accumulator (installers push as they progress): $changes are the
 * writes that actually happened (or, under --dry-run, would happen), $notes are
 * informational lines to echo, and $errors are per-step failures. `ok()` is
 * false as soon as any error is recorded so the command can exit non-zero while
 * still reporting partial progress.
 */
final class InstallResult
{
    /**
     * @param  string[]  $changes
     * @param  string[]  $notes
     * @param  string[]  $errors
     */
    public function __construct(
        private array $changes = [],
        private array $notes = [],
        private array $errors = [],
    ) {}

    public function addChange(string $change): self
    {
        $this->changes[] = $change;

        return $this;
    }

    public function addNote(string $note): self
    {
        $this->notes[] = $note;

        return $this;
    }

    public function addError(string $error): self
    {
        $this->errors[] = $error;

        return $this;
    }

    public function ok(): bool
    {
        return $this->errors === [];
    }

    /**
     * @return string[]
     */
    public function changes(): array
    {
        return $this->changes;
    }

    /**
     * @return string[]
     */
    public function notes(): array
    {
        return $this->notes;
    }

    /**
     * @return string[]
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * True when the install made no changes at all — the signal a re-run uses to
     * report "already installed, nothing to do".
     */
    public function madeNoChanges(): bool
    {
        return $this->changes === [];
    }

    /**
     * Merge another result into this one (used to fold per-gateway results into
     * a command-level summary).
     */
    public function merge(self $other): self
    {
        $this->changes = array_merge($this->changes, $other->changes);
        $this->notes = array_merge($this->notes, $other->notes);
        $this->errors = array_merge($this->errors, $other->errors);

        return $this;
    }
}
