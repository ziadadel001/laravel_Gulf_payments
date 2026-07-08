<?php

declare(strict_types=1);

namespace Gulf\Payments\Diagnostics;

/**
 * The outcome of a single DoctorRule::run() call: a stable key, a severity,
 * a human message, and optional structured details (surfaced verbatim under
 * --json).
 */
final readonly class DoctorResult
{
    /**
     * @param  array<string, mixed>  $details
     */
    public function __construct(
        public string $key,
        public DoctorStatus $status,
        public string $message,
        public array $details = [],
    ) {}

    /**
     * @param  array<string, mixed>  $details
     */
    public static function ok(string $key, string $message, array $details = []): self
    {
        return new self($key, DoctorStatus::Ok, $message, $details);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function warning(string $key, string $message, array $details = []): self
    {
        return new self($key, DoctorStatus::Warning, $message, $details);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    public static function error(string $key, string $message, array $details = []): self
    {
        return new self($key, DoctorStatus::Error, $message, $details);
    }

    /**
     * @return array{key: string, status: string, message: string, details: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'status' => $this->status->value,
            'message' => $this->message,
            'details' => $this->details,
        ];
    }
}
