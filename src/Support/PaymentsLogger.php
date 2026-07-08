<?php

declare(strict_types=1);

namespace Gulf\Payments\Support;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Log\LogManager;
use Psr\Log\LoggerInterface;

/**
 * The engine's structured logger. It wraps the framework log manager and:
 *
 *  - resolves config('payments.logging.channel', 'payments') and FALLS BACK to
 *    the default logger when that channel is not defined under logging.channels
 *    (so a fresh install with no dedicated 'payments' channel never crashes boot);
 *  - runs Redactor::redact() over every context array before it is written, so no
 *    PII/PAN from a raw provider payload is ever logged at rest;
 *  - never throws — a logging failure must never break a payment flow.
 *
 * The resolved channel is memoized per instance.
 */
final class PaymentsLogger
{
    private ?LoggerInterface $channel = null;

    public function __construct(
        private readonly LogManager $log,
        private readonly Redactor $redactor,
        private readonly ConfigRepository $config,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public function info(string $message, array $context = []): void
    {
        $this->write('info', $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function warning(string $message, array $context = []): void
    {
        $this->write('warning', $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    public function error(string $message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function write(string $level, string $message, array $context): void
    {
        try {
            $this->logger()->{$level}($message, $this->redactor->redact($context));
        } catch (\Throwable) {
            // Logging must never throw into a payment flow — swallow.
        }
    }

    /**
     * Resolve (and memoize) the target channel: the configured
     * payments.logging.channel when it is a defined logging channel, otherwise
     * the application default channel.
     */
    private function logger(): LoggerInterface
    {
        if ($this->channel !== null) {
            return $this->channel;
        }

        $name = $this->config->get('payments.logging.channel', 'payments');
        $name = is_string($name) && $name !== '' ? $name : null;

        $channels = $this->config->get('logging.channels', []);
        $defined = is_array($channels) && $name !== null && array_key_exists($name, $channels);

        try {
            return $this->channel = $defined
                ? $this->log->channel($name)
                : $this->log->channel();
        } catch (\Throwable) {
            // A misconfigured channel must not crash — fall back to the default.
            return $this->channel = $this->log->channel();
        }
    }
}
