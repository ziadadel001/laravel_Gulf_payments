<?php

declare(strict_types=1);

namespace Gulf\Payments\Support;

use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * The shared settlement retry-ceiling policy (Wave 3).
 *
 * Both deferred-settlement paths reuse this to decide when a declined off-session
 * charge should STOP being retried:
 *  - PaymentManager::settleBalance() (deposit_balance balance charge), counting
 *    the opt-in payments.settle_attempts column; and
 *  - PaymentManager::chargeSubscription() dunning (recurring renewals), counting
 *    the subscription's retry_attempt.
 *
 * It is a pure, stateless reader of config('payments.settlement.*'); the config
 * keys are read WITH defaults so it behaves correctly even before the integrator
 * adds the config block (max_attempts = 6, hard_decline_is_terminal = true). The
 * container autowires it (its only dependency is the config repository), so no
 * provider binding is required.
 */
final class SettlementPolicy
{
    /**
     * Decline codes that indicate the card can never succeed off-session, so a
     * retry is pointless — short-circuited to terminal when hard-decline
     * termination is enabled.
     *
     * @var list<string>
     */
    private const HARD_DECLINE_CODES = ['lost_card', 'stolen_card', 'fraudulent'];

    public function __construct(private readonly ConfigRepository $config) {}

    /**
     * The maximum number of declined attempts before a settlement is abandoned.
     */
    public function maxAttempts(): int
    {
        return (int) $this->config->get('payments.settlement.max_attempts', 6);
    }

    /**
     * Whether a hard-decline code terminates settlement immediately, regardless
     * of the attempt count.
     */
    public function hardDeclineIsTerminal(): bool
    {
        return (bool) $this->config->get('payments.settlement.hard_decline_is_terminal', true);
    }

    public function isHardDecline(?string $declineCode): bool
    {
        return $declineCode !== null && in_array($declineCode, self::HARD_DECLINE_CODES, true);
    }

    /**
     * Given the attempt count SO FAR (including the just-failed attempt) and the
     * gateway's decline code, is this settlement exhausted (do NOT retry again)?
     */
    public function isExhausted(int $attempts, ?string $declineCode): bool
    {
        if ($this->hardDeclineIsTerminal() && $this->isHardDecline($declineCode)) {
            return true;
        }

        return $attempts >= $this->maxAttempts();
    }
}
