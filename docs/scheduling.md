# Scheduling — the safety-net jobs

`gulf/payments` ships five scheduled jobs. They are the **safety net**: the
webhook ingress and the manager operations are the primary path, and these jobs
catch what the primary path misses — a lost webhook, an expired hold nobody
captured, a deferred balance that came due, a subscription renewal, a dispute
deadline. None of them move money on their own beyond the intent already
recorded on a ledger row; each is idempotent and safe to run on a tight cadence.

| Job (`Gulf\Payments\Jobs\…`) | Default cadence | What it does | Deadline it protects |
| --- | --- | --- | --- |
| `ReconcilePendingPayments` | every 10 min | Polls `retrieve()` for rows stuck in an early state (`created`/`processing`/`requires_action`) past a threshold and applies the authoritative gateway status through the same transitioner a webhook would use. | Lost / `202`-raced webhooks — this is what makes the webhook-before-initiate race self-heal. |
| `ExpireHeldPayments` | every 5 min | Voids every `Authorized`/`RequiresCapture` hold whose `expires_at` is in the past → `Canceled` (fires `PaymentCanceled`). | The `book_pay_later` `hold_for` deadline — auto-voids before the gateway's own authorization window lapses. |
| `SettleDueBalances` | hourly | Off-session-charges every `deposit_balance` row with a positive `balance_due` past `balance_due_at` (fires `PaymentBalanceCharged`). | The `deposit_balance` `balance_due_at` deadline. |
| `SettleDueSubscriptions` | hourly | Renews every `active`/`past_due` subscription whose `next_charge_at` has passed via `chargeSubscription($uuid, 'job')`. **No-op unless the `subscriptions` module is installed.** | The `recurring` `next_charge_at` renewal date. |
| `RemindDisputeEvidence` | daily | Dispatches `DisputeEvidenceDue` for every dispute whose `evidence_due_at` falls within the reminder window. **No-op unless the `disputes` module is installed.** | The chargeback evidence deadline (`config('payments.disputes.evidence_reminder_hours')`, default 24h look-ahead). |

Each job resolves its logger/metrics defensively and guards every row with a
`\Throwable` catch, so one bad row (or a missing observability binding) never
aborts the sweep. A hard decline inside `SettleDueBalances` /
`SettleDueSubscriptions` is swallowed by the sweep — the manager has already
recorded the failed attempt and advanced the dunning ladder — leaving the work
for the next run.

> For redirect/BNPL gateways with their own post-approval windows — e.g.
> Tamara's 72h authorise / 21d capture deadlines (see
> [gateways/tamara.md](gateways/tamara.md)) — the reconcile poll is what keeps
> your ledger converged when a confirmation webhook is missed, so keep
> `ReconcilePendingPayments` scheduled even when webhooks are enabled.

## Auto-register (the zero-code path)

Set one flag and the package registers the jobs on your scheduler for you — no
`routes/console.php` edits:

```env
PAYMENTS_SCHEDULE_AUTO=true
```

```php
// config/payments.php → schedule
'schedule' => [
    'auto_register' => env('PAYMENTS_SCHEDULE_AUTO', false),   // false ⇒ strict no-op
    'queue' => env('PAYMENTS_SCHEDULE_QUEUE'),                 // optional shared queue
    'connection' => env('PAYMENTS_SCHEDULE_CONNECTION'),       // optional shared connection
    'reconcile' => ['cron' => null],            // per-job cron override
    'expire' => ['cron' => null],
    'settle' => ['cron' => null],
    'settle_subscriptions' => ['cron' => null],
    'dispute_reminder' => ['cron' => null],
],
```

`ScheduleRegistrar` wires each job when `auto_register` is `true`:

- The **three core** jobs (`ReconcilePendingPayments`, `ExpireHeldPayments`,
  `SettleDueBalances`) are always registered.
- `SettleDueSubscriptions` is registered **only** when
  `config('payments.schema.subscriptions')` is on.
- `RemindDisputeEvidence` is registered **only** when
  `config('payments.schema.disputes')` is on.
- Every job is scheduled `->withoutOverlapping()` and honors the optional shared
  `queue`/`connection`.
- A per-job `cron` string overrides the shipped default cadence when set;
  otherwise the defaults in the table above apply.

A `false` (default) `auto_register` is a **strict no-op** — nothing is scheduled,
so an app that prefers to wire its own entries is unaffected.

## Manual registration

If you keep `auto_register` false, add the entries to your own console schedule.
Each job's cadence is a sensible default you can tune:

```php
use Illuminate\Support\Facades\Schedule;
use Gulf\Payments\Jobs\{
    ReconcilePendingPayments,
    ExpireHeldPayments,
    SettleDueBalances,
    SettleDueSubscriptions,
    RemindDisputeEvidence,
};

Schedule::job(new ReconcilePendingPayments)->everyTenMinutes();
Schedule::job(new ExpireHeldPayments)->everyFiveMinutes();
Schedule::job(new SettleDueBalances)->hourly();
Schedule::job(new SettleDueSubscriptions)->hourly();   // only with the subscriptions module
Schedule::job(new RemindDisputeEvidence)->daily();     // only with the disputes module
```

## Choosing a cadence

- **`ReconcilePendingPayments`** — the reconcile threshold is
  `config('payments.idempotency.reuse_window')` seconds of inactivity, so
  running it more often than that window buys nothing. Ten minutes is a good
  default; tighten it if you run **webhooks off** (poll-only confirmation), where
  it becomes the *only* confirmation channel.
- **`ExpireHeldPayments`** — run at least as often as your tightest `hold_for`
  precision demands. Five minutes bounds the over-hold to five minutes.
- **`SettleDueBalances` / `SettleDueSubscriptions`** — hourly is ample for
  date-based deadlines; a decline simply leaves the row for the next run.
- **`RemindDisputeEvidence`** — daily is the intent (one reminder per day inside
  the look-ahead window).

## Related

- [flows/book-pay-later.md](flows/book-pay-later.md) — the holds `ExpireHeldPayments` voids.
- [flows/deposit-balance.md](flows/deposit-balance.md) — the balances `SettleDueBalances` charges.
- [flows/recurring.md](flows/recurring.md) — the subscriptions `SettleDueSubscriptions` renews.
- [webhooks.md](webhooks.md) — the primary confirmation channel `ReconcilePendingPayments` backstops.
- [schema-modules.md](schema-modules.md) — the modules that gate the last two jobs.
