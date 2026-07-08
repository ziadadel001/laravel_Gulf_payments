<?php

declare(strict_types=1);

namespace Gulf\Payments\Exceptions;

/**
 * The abstract base for every exception the package throws — one catch to rule
 * them all. Carries an optional structured context bag; callers MUST pass it
 * through Support\Redactor before logging, as it may hold raw provider data.
 */
abstract class PaymentException extends \RuntimeException
{
    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        string $message = '',
        protected array $context = [],
        int $code = 0,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, $code, $previous);
    }

    /**
     * Structured context (request id, decline code, raw, ...). REDACT before logging.
     *
     * @return array<string, mixed>
     */
    public function context(): array
    {
        return $this->context;
    }
}
