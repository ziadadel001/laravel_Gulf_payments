<?php

declare(strict_types=1);

namespace Gulf\Payments\Support;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * The gate for Wave-2 optional schema modules.
 *
 * A module is "available" only when BOTH hold:
 *   1. its config flag is explicitly true — config('payments.schema.<module>')
 *      === true; and
 *   2. its backing table actually exists on the payments connection.
 *
 * The flag is checked FIRST and short-circuits: when it is off (the Wave-1
 * default for every module) enabled() returns false WITHOUT ever touching the
 * database — no hasTable() / schema call is made. The flag accepts real booleans
 * and truthy strings ('1'/'true'/'on'/'yes'). When the flag is on the table
 * presence is probed once and memoized for the LIFETIME OF THIS INSTANCE — the
 * class is a singleton, so under Octane/long-lived workers a table created mid
 * process stays cached as absent until flush() is called (or the worker restarts).
 *
 * Nothing in Wave 1 writes these tables; this is purely the linchpin gate the
 * Wave-2 features consult before reading/writing an optional table.
 */
final class SchemaFeatures
{
    /**
     * module key => backing table name.
     *
     * The canonical single source of truth for the opt-in module set — the
     * vendor:publish groups derive their module list from array_keys() of this
     * const so a new module is registered in exactly one place.
     *
     * @var array<string, string>
     */
    public const MODULE_TABLES = [
        'customers' => 'payment_customers',
        'vault' => 'payment_methods',
        'refunds' => 'payment_refunds',
        'disputes' => 'payment_disputes',
        'line_items' => 'payment_line_items',
        'ledger' => 'payment_transactions',
        'audit' => 'payment_status_transitions',
        'payouts' => 'payment_payouts',
        'fees' => 'payment_fees',
        'subscriptions' => 'payment_subscriptions',
        'connected_accounts' => 'payment_connected_accounts',
        'transfers' => 'payment_transfers',
    ];

    /**
     * Per-request memo of hasTable() results, keyed by table name.
     *
     * @var array<string, bool>
     */
    private array $tableExists = [];

    public function __construct(
        private readonly ConfigRepository $config,
        private readonly ConnectionResolverInterface $connections,
    ) {}

    /**
     * Is the optional schema $module both enabled by config AND backed by an
     * existing table? Returns false (with NO database hit) whenever the flag is
     * off or the module name is unknown.
     */
    public function enabled(string $module): bool
    {
        // Flag off → short-circuit, never touch the DB. Accepts real booleans and
        // truthy strings ('1'/'true'/'on'/'yes'); null or unrecognized reads as off
        // (a set-but-string env value must never silently disable a paid-for module).
        if (filter_var($this->config->get('payments.schema.'.$module), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== true) {
            return false;
        }

        $table = self::MODULE_TABLES[$module] ?? null;

        if ($table === null) {
            return false;
        }

        return $this->hasTable($table);
    }

    /**
     * The table backing a module, or null when the module name is unknown.
     */
    public function tableFor(string $module): ?string
    {
        return self::MODULE_TABLES[$module] ?? null;
    }

    /**
     * Forget the memoized table-presence probes. Call this after publishing and
     * running a module's migrations mid-process (e.g. from the installer) so a
     * table created this process is seen without a worker restart.
     */
    public function flush(): void
    {
        $this->tableExists = [];
    }

    /**
     * Probe (and memoize) whether $table exists on the payments connection.
     */
    private function hasTable(string $table): bool
    {
        if (array_key_exists($table, $this->tableExists)) {
            return $this->tableExists[$table];
        }

        $name = $this->config->get('payments.persistence.connection');

        /** @var Connection $connection */
        $connection = $this->connections->connection(is_string($name) ? $name : null);

        return $this->tableExists[$table] = $connection->getSchemaBuilder()->hasTable($table);
    }
}
