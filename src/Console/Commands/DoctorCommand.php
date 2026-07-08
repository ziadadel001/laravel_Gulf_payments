<?php

declare(strict_types=1);

namespace Gulf\Payments\Console\Commands;

use Gulf\Payments\Diagnostics\DoctorContext;
use Gulf\Payments\Diagnostics\DoctorResult;
use Gulf\Payments\Diagnostics\DoctorRule;
use Gulf\Payments\Diagnostics\DoctorRuleRegistry;
use Gulf\Payments\Diagnostics\DoctorStatus;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * `php artisan payments:doctor` — a network-free health check composed of
 * Diagnostics\DoctorRule objects (Diagnostics\DoctorRuleRegistry). Dev rules
 * always run; --prod additionally runs the read-only production rules.
 *
 * Exit codes:
 *   0 — every rule reported Ok.
 *   1 — at least one Warning and no Error (unless --strict, see below).
 *   2 — at least one Error, OR at least one Warning when --strict is passed.
 *
 * Registered by PaymentsServiceProvider (in the runningInConsole() commands([...])
 * call). Tests may also construct + run it directly without the provider (see
 * tests/Feature/DoctorCommandTest.php).
 */
final class DoctorCommand extends Command
{
    /** @var string */
    protected $signature = 'payments:doctor
        {--prod : Also run the read-only production checks}
        {--json : Output a machine-readable JSON report}
        {--strict : Treat any warning as a failing (exit 2) run}';

    /** @var string */
    protected $description = 'Diagnose the payments package configuration and runtime health.';

    public function __construct(
        private readonly DoctorRuleRegistry $registry,
    ) {
        parent::__construct();
    }

    public function handle(ConfigRepository $config): int
    {
        $prod = (bool) $this->option('prod');
        $context = new DoctorContext($config, $this->laravel, $prod);

        $rules = $this->registry->devRules();

        if ($prod) {
            $rules += $this->registry->prodRules();
        }

        $results = [];

        foreach ($rules as $key => $rule) {
            $results[] = $this->runRule((string) $key, $rule, $context);
        }

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode(
                array_map(static fn (DoctorResult $result): array => $result->toArray(), $results),
                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES,
            ));
        } else {
            $this->renderTable($results);
        }

        return $this->exitCode($results, (bool) $this->option('strict'));
    }

    /**
     * Run a single rule, converting any uncaught exception into a failing
     * result for that rule's key rather than aborting the whole report.
     */
    private function runRule(string $key, DoctorRule $rule, DoctorContext $context): DoctorResult
    {
        try {
            return $rule->run($context);
        } catch (\Throwable $e) {
            return DoctorResult::error($key, 'Rule threw: '.$e->getMessage());
        }
    }

    /**
     * @param  list<DoctorResult>  $results
     */
    private function renderTable(array $results): void
    {
        $this->table(
            ['Check', 'Status', 'Message'],
            array_map(static fn (DoctorResult $result): array => [
                $result->key,
                strtoupper($result->status->value),
                $result->message,
            ], $results),
        );
    }

    /**
     * @param  list<DoctorResult>  $results
     */
    private function exitCode(array $results, bool $strict): int
    {
        $severity = 0;

        foreach ($results as $result) {
            $severity = max($severity, $result->status->severity());
        }

        if ($severity === DoctorStatus::Error->severity()) {
            return 2;
        }

        if ($severity === DoctorStatus::Warning->severity()) {
            return $strict ? 2 : 1;
        }

        return 0;
    }
}
