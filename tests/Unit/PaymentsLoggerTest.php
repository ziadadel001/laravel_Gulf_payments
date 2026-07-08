<?php

declare(strict_types=1);

use Gulf\Payments\Support\PaymentsLogger;
use Gulf\Payments\Support\Redactor;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Log\LogManager;
use Psr\Log\LoggerInterface;

/**
 * PaymentsLogger resolves the configured channel, falls back to the default when
 * that channel is undefined (never crashing boot), and redacts every context
 * array before writing.
 */
afterEach(function (): void {
    Mockery::close();
});

it('falls back to the default channel when the configured channel is undefined', function (): void {
    /** @var ConfigRepository $config */
    $config = app(ConfigRepository::class);
    $config->set('payments.logging.channel', 'payments'); // not defined under logging.channels
    $config->set('logging.channels', []);

    $psr = Mockery::spy(LoggerInterface::class);

    $manager = Mockery::mock(LogManager::class);
    // Undefined channel → default channel resolved (no name argument).
    $manager->shouldReceive('channel')->withNoArgs()->andReturn($psr);

    $logger = new PaymentsLogger($manager, new Redactor, $config);
    $logger->info('boot ok');

    $psr->shouldHaveReceived('info')->with('boot ok', []);
});

it('uses the configured channel when it is defined', function (): void {
    /** @var ConfigRepository $config */
    $config = app(ConfigRepository::class);
    $config->set('payments.logging.channel', 'payments');
    $config->set('logging.channels.payments', ['driver' => 'null']);

    $psr = Mockery::spy(LoggerInterface::class);

    $manager = Mockery::mock(LogManager::class);
    $manager->shouldReceive('channel')->with('payments')->andReturn($psr);

    $logger = new PaymentsLogger($manager, new Redactor, $config);
    $logger->warning('heads up');

    $psr->shouldHaveReceived('warning')->with('heads up', []);
});

it('redacts sensitive keys in the context before logging', function (): void {
    /** @var ConfigRepository $config */
    $config = app(ConfigRepository::class);
    $config->set('logging.channels', []);

    $psr = Mockery::spy(LoggerInterface::class);
    $manager = Mockery::mock(LogManager::class);
    $manager->shouldReceive('channel')->andReturn($psr);

    $logger = new PaymentsLogger($manager, new Redactor, $config);
    $logger->error('charge failed', [
        'api_key' => 'sk_live_supersecret',
        'client_secret' => 'pi_secret',
        'order' => 42,
    ]);

    $psr->shouldHaveReceived('error')->withArgs(function (string $message, array $context): bool {
        return $message === 'charge failed'
            && $context['api_key'] === Redactor::MASK
            && $context['client_secret'] === Redactor::MASK
            && $context['order'] === 42;
    });
});

it('never throws even if the underlying logger blows up', function (): void {
    /** @var ConfigRepository $config */
    $config = app(ConfigRepository::class);
    $config->set('logging.channels', []);

    $manager = Mockery::mock(LogManager::class);
    $manager->shouldReceive('channel')->andThrow(new RuntimeException('log backend down'));

    $logger = new PaymentsLogger($manager, new Redactor, $config);

    // Must swallow — a logging failure cannot break a payment flow.
    $logger->info('still fine', ['a' => 'b']);
})->throwsNoExceptions();
