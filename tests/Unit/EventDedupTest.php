<?php

declare(strict_types=1);

use Gulf\Payments\Support\EventDedup;
use Illuminate\Support\Carbon;

/**
 * EventDedup::key() is a pure, deterministic sha256 over
 * "{gateway}|{reference}|{status}|{iso8601}".
 */
beforeEach(function (): void {
    $this->dedup = new EventDedup;
    $this->at = Carbon::parse('2026-07-07T12:00:00+00:00');
});

it('is deterministic for identical inputs', function (): void {
    $a = $this->dedup->key('stripe', 'pi_123', 'succeeded', $this->at);
    $b = $this->dedup->key('stripe', 'pi_123', 'succeeded', $this->at);

    expect($a)->toBe($b)
        ->and($a)->toMatch('/^[0-9a-f]{64}$/'); // hex sha256
});

it('changes when any field changes', function (): void {
    $base = $this->dedup->key('stripe', 'pi_123', 'succeeded', $this->at);

    expect($this->dedup->key('paypal', 'pi_123', 'succeeded', $this->at))->not->toBe($base)
        ->and($this->dedup->key('stripe', 'pi_999', 'succeeded', $this->at))->not->toBe($base)
        ->and($this->dedup->key('stripe', 'pi_123', 'failed', $this->at))->not->toBe($base)
        ->and($this->dedup->key('stripe', 'pi_123', 'succeeded', $this->at->copy()->addSecond()))->not->toBe($base);
});

it('matches the documented sha256 formula exactly', function (): void {
    $expected = hash(
        'sha256',
        'stripe|pi_123|succeeded|'.$this->at->format(DateTimeInterface::ATOM),
    );

    expect($this->dedup->key('stripe', 'pi_123', 'succeeded', $this->at))->toBe($expected);
});
