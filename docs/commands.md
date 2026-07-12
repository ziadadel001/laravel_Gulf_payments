# Artisan commands

Every command below is registered automatically by `PaymentsServiceProvider`
when the app runs in the console — there is nothing to wire. They divide into
four groups: **install/setup**, **diagnostics & introspection**, **backfill**,
and **scaffolding** (`make:*`).

A recurring design rule across the package: commands that would touch your files
**instruct, never silently rewrite**. `payments:config:diff`,
`payments:webhook:listen`, `--preset`, and the `make:*` generators all print
paste-ready snippets and registration lines rather than editing your config,
providers, or `EventServiceProvider`.

| Command | What it does |
| --- | --- |
| [`payments:install`](#paymentsinstall) | Publish config, migrations, gateways, and opt-in schema modules. |
| [`payments:doctor`](#paymentsdoctor) | Network-free config + runtime health check. |
| [`payments:flows`](#paymentsflows) | List configured flows, their params, and param schemas. |
| [`payments:status`](#paymentsstatus) | Inspect a single payment record + its ledger and parent/child links. |
| [`payments:config:diff`](#paymentsconfigdiff) | Report config keys the installed package ships that your file is missing. |
| [`payments:webhook:listen`](#paymentswebhooklisten) | Print webhook-tunnel guidance (never spawns a process). |
| [`payments:backfill-refunds`](#paymentsbackfill-refunds) | Backfill `payment_refunds` from retained webhook payloads. |
| [`payments:backfill-connected-accounts`](#paymentsbackfill-connected-accounts) | Backfill `payment_connected_accounts` from retained connect webhooks. |
| [`payments:make:listener`](#paymentsmakelistener) | Generate a durable scoped payment-event listener. |
| [`payments:make:gateway`](#paymentsmakegateway) | Scaffold a new gateway driver + installer + conformance test. |
| [`payments:make:flow`](#paymentsmakeflow) | Scaffold a new flow strategy skeleton. |

---

## `payments:install`

The one-shot installer. Every step is **idempotent**, so a fix-and-rerun is
safe. It always publishes the core scaffolding first (`config/payments.php` + the
two core ledger migrations), then the selected gateways and optional schema
modules.

```bash
php artisan payments:install                      # interactive: pick gateways + modules
php artisan payments:install --gateway=stripe     # non-interactive, one gateway
php artisan payments:install --all --full         # every gateway + every schema module
php artisan payments:install --with=refunds --with=disputes   # modules only
php artisan payments:install --gateway=tabby --stubs          # + opt-in HTTP stubs
php artisan payments:install --preset=bookings    # print a vertical's config guidance
php artisan payments:install --gateway=stripe --dry-run       # show changes, write nothing
```

| Flag | Effect |
| --- | --- |
| `--gateway=*` | Non-interactive gateway key(s), e.g. `--gateway=stripe --gateway=tabby`. |
| `--all` | Install every registered gateway. |
| `--with=*` | Publish the named optional schema module migration(s), e.g. `--with=refunds`. Dashes are normalized to underscores. Unknown module → hard error listing the valid keys. |
| `--full` | Publish **every** optional schema module. |
| `--stubs` | Also publish the selected gateway(s)' opt-in HTTP stubs (checkout controller + route, webhook controller + route). Never published on a bare install; idempotent via each stub's merge strategy. |
| `--preset=` | Print config guidance for a business vertical (`ecommerce`, `saas`, `bookings`, `donations`, `invoicing`, `gulf`). **Guidance only** — prints the `flows`/`money`/`schedule` fragment and reminds you to set `PAYMENTS_PRESET`; it never rewrites PHP. Unknown preset → hard error. |
| `--dry-run` | Show every change without writing anything. Keeps the safe path (never shells out). |

**Selection rules.** A non-interactive run with neither `--gateway` nor `--all`
errors clearly (no silent default) — unless only schema modules were requested
(`--with`/`--full`), which is a valid modules-only run. Interactive runs offer a
Laravel Prompts multiselect for gateways and, afterward, one for schema modules.

**The v2.5.1 SDK auto-install offer.** When a selected gateway declares a
composer SDK it is missing (only Stripe today — `stripe/stripe-php`), an
**interactive** run offers, behind a confirm, to run `composer require` for you
(streaming composer's output). CI / `--no-interaction` / `--dry-run` keep the
safe **instruct-only** path — they never shell out; the exact line is printed as
a note. The requirement is passed as an argv array, so a `^`-prefixed constraint
is never shell-interpreted (including on Windows).

Full walkthrough: the top-level [README](../README.md) and
[configuration.md](configuration.md). Schema modules:
[schema-modules.md](schema-modules.md).

---

## `payments:doctor`

A **network-free** health check composed of diagnostic rules. Dev rules always
run; `--prod` additionally runs the read-only production rules (webhook lag,
stuck payments, expiring holds — thresholds under `config('payments.doctor')`).

```bash
php artisan payments:doctor
php artisan payments:doctor --prod --strict
php artisan payments:doctor --json
```

| Flag | Effect |
| --- | --- |
| `--prod` | Also run the read-only production checks. |
| `--json` | Emit a machine-readable JSON report. |
| `--strict` | Treat any warning as a failing run (exit 2). |

**Exit codes:** `0` every rule Ok · `1` at least one warning and no error
(unless `--strict`) · `2` at least one error, or any warning under `--strict`.
Use it in CI and as a deploy gate.

---

## `payments:flows`

Read-only introspection over `config('payments.flows')`. For each configured
flow it prints the gateway, strategy, and configured params; when the resolved
strategy implements `Contracts\DescribesParams` it also prints the declared param
schema alongside your configured value. **Network-free** — it resolves the flow
strategy class only, never a gateway driver.

```bash
php artisan payments:flows
php artisan payments:flows --flow=pay_now
php artisan payments:flows --json
```

| Flag | Effect |
| --- | --- |
| `--flow=` | Only show the named flow. |
| `--json` | Emit a machine-readable JSON report. |

---

## `payments:status`

A read-only record inspector — turns tinker-spelunking a stuck row (especially
`deposit_balance`'s parent/child failure model) into one command. It renders the
status, the amount ledger, and the parent/child linkage, reading through the
existing `PaymentRepository`.

```bash
php artisan payments:status 0192f...-uuid
php artisan payments:status 0192f...-uuid --json
```

| Argument / flag | Role |
| --- | --- |
| `uuid` | The payment's public UUID (required). |
| `--json` | Emit a machine-readable JSON report. |

---

## `payments:config:diff`

**Report-only.** A second `payments:install` no-ops on an existing published
config, so gateways/flows/sections the package ships in a later version can never
reach an early adopter's config without hand-diffing. This command loads the
package's own reference `config/payments.php` and reports, as paste-ready
`var_export()` snippets:

- top-level keys the reference has that your file is missing entirely (a whole
  new section);
- entries missing one level into `gateways` and `flows` (a new gateway/flow your
  file predates).

```bash
php artisan payments:config:diff
php artisan payments:config:diff --json
```

It **never writes** your config file — auto-injecting into a hand-edited
return-array is exactly the class of silent corruption the package exists to
prevent.

---

## `payments:webhook:listen`

**Guidance only.** Prints the exact `stripe listen` command, where the printed
`whsec_...` secret goes, and a replay curl — it never spawns a tunnel or CLI
process itself (owning ngrok/stripe-cli lifecycle is out of scope).

```bash
php artisan payments:webhook:listen
php artisan payments:webhook:listen --gateway=stripe --url=http://localhost:8000
```

| Flag | Effect |
| --- | --- |
| `--gateway=` | Which gateway to print guidance for (defaults to `stripe`; the `{prefix}/{gateway}` route shape is the same for any gateway). |
| `--url=` | Override the local app URL (defaults to `config('app.url')`). |

See [webhooks.md](webhooks.md) for the ingress contract.

---

## `payments:backfill-refunds`

Best-effort retro backfill of `payment_refunds` rows from the retained
`payment_webhook_events.payload` JSON (the dedupe/audit store the base schema
already keeps). Run it after enabling the `refunds` module to catch refunds that
happened before it was on.

```bash
php artisan payments:backfill-refunds --dry-run
php artisan payments:backfill-refunds
```

- **Idempotent** — `RefundSync` upserts on `(gateway, gateway_reference)`, the
  same identity the live webhook/API write sites use.
- **Best-effort** — a retained event whose reference no longer matches a payment,
  or whose payload shape is unrecognized, is silently skipped rather than
  failing the run (the aggregate `amount_refunded` was always the source of
  truth and is untouched).
- **Module-gated** — a clear no-op failure when the `refunds` module is off.

`--dry-run` reports what would be written without persisting.

---

## `payments:backfill-connected-accounts`

Mirrors `payments:backfill-refunds` exactly, for `payment_connected_accounts`
rows from the retained `/connect` webhook payloads. `ConnectedAccountSync` upserts
on `(gateway, gateway_reference, tenant_id)`; module-gated on
`connected_accounts`; `--dry-run` supported. Run it after enabling the
`connected_accounts` module to catch accounts that changed before it was on.

```bash
php artisan payments:backfill-connected-accounts --dry-run
php artisan payments:backfill-connected-accounts
```

---

## `payments:make:listener`

Generates a durable `Listeners\ScopedPaymentListener` subclass into your app and
**prints** the `EventServiceProvider` registration line (it never edits your
provider).

```bash
php artisan payments:make:listener SendReceiptEmail --event=PaymentCaptured
```

| Argument / flag | Role |
| --- | --- |
| `name` | The listener class name (required). |
| `--event=` | The domain event — a short name resolved against `Gulf\Payments\Events`, or a fully qualified class. See [events.md](events.md). |
| `--force` | Overwrite the file if it exists. |

---

## `payments:make:gateway`

Scaffolds a new gateway driver targeting the Wave-4 anchors: a `Gateway`
extending `AbstractGateway`, an `Installer` extending `AbstractGatewayInstaller`,
a `StatusMapper`, a `WebhookParser`, and a conformance-test skeleton extending
`Testing\DriverConformanceTest`. It **prints** the
`config('payments.gateways.<key>')` block and the installer-registry line — it
never edits a provider or config for you.

```bash
php artisan payments:make:gateway Tap --key=tap --label="Tap Payments"
```

| Argument / flag | Role |
| --- | --- |
| `name` | The gateway class prefix, e.g. `Tap`. |
| `--key=` | The machine key matching `config('payments.gateways.<key>')` (defaults to snake_case of `name`). |
| `--label=` | Human label for the install multiselect (defaults to Title Case of `name`). |
| `--force` | Overwrite files that already exist. |

---

## `payments:make:flow`

Emits a `Contracts\PaymentFlow` strategy skeleton and **prints** the
`config('payments.flows.*')` block + the `Payments::registerFlow()` line (it
never edits config or a provider).

```bash
php artisan payments:make:flow InstallmentFlow --strategy=installment
```

| Argument / flag | Role |
| --- | --- |
| `name` | The flow class name, e.g. `InstallmentFlow`. |
| `--strategy=` | The strategy machine name matching `config('payments.flows.*.strategy')` (defaults to snake_case of `name`). |
| `--force` | Overwrite the file if it exists. |
