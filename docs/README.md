# `gulf/payments` — documentation

Configuration-driven, gateway-agnostic payment **orchestration** for Laravel. Gateway
drivers expose low-level **primitives** (`createIntent`, `createCheckoutSession`,
`authorize`, `capture`, `void`, `refund`, `retrieve`, `parseWebhook`); named **flows**
compose them into the behaviours you ship (pay now, hold / pay later, deposit / balance,
hosted checkout, recurring, save card). The headline promise: **any flow, any option — a
developer integrates any gateway with only config + facade calls + `payments:install`, zero
application code.**

Five gateways ship today — **Stripe** (flagship, full-featured) plus **Paymob**,
**MyFatoorah**, **Tabby**, and **Tamara**. This page is the entry point; the top-level
[`../README.md`](../README.md) is the narrative quick-start.

> **New here?** Start with the top-level [Zero-code Stripe in 5 minutes](../README.md#zero-code-stripe-in-5-minutes),
> then [Configuration](configuration.md) and your gateway's page below.

---

## Getting started & configuration

| Doc | What it covers |
|---|---|
| [`../README.md`](../README.md) | The narrative README — install, the five flows, the fluent builder, presets, the opt-in schema, scheduling, events, the full config reference. |
| [configuration.md](configuration.md) | Annotated `config/payments.php` — every key, flow/param binding, the two toggles (webhook-or-not, idempotency-or-not), presets, and the opt-in schema flags. |
| [status-endpoint.md](status-endpoint.md) | The opt-in status-polling JSON endpoint and the auth-vs-ownership money-safety rule (auth alone is not ownership). |
| [testing.md](testing.md) | The first-class testing fake (`Payments::fake()`), network-free driver tests, and the conformance kit. |
| [known-limitations.md](known-limitations.md) | Operational caveats and the v2 roadmap. |

## Gateways

Each gateway page is an honest, code-grounded fit matrix: the `supports()` capability table,
which flows light up config-only, the config block + env keys, webhook verification, the
reference/return model, and every disclaimed capability or open decision.

| Gateway | Region / type | Doc |
|---|---|---|
| **Stripe** | Global — cards, 3DS, hosted checkout, holds, Connect marketplace | [gateways/stripe.md](gateways/stripe.md) |
| **Paymob** | Egypt / MENA — hosted checkout + capture/void/refund + browser return | [gateways/paymob.md](gateways/paymob.md) |
| **MyFatoorah** | Kuwait / GCC / MENA aggregator (KNET, mada, cards, Apple Pay) | [gateways/myfatoorah.md](gateways/myfatoorah.md) |
| **Tabby** | BNPL — KSA / UAE / Kuwait — hosted checkout + manual capture | [gateways/tabby.md](gateways/tabby.md) |
| **Tamara** | BNPL — KSA / UAE / Bahrain / Kuwait / Oman — hosted checkout + authorise seam | [gateways/tamara.md](gateways/tamara.md) |
| _PayPal_ *(blueprint)* | Design doc — proves the frozen contract needs no new primitive for PayPal Orders v2 | [gateways/paypal.md](gateways/paypal.md) |
| _Gulf PSP_ *(blueprint)* | Design doc — Tap / PayTabs / Moyasar return-URL (MD5/HMAC) fit matrix | [gateways/gulf-psp.md](gateways/gulf-psp.md) |

## Flows

A flow binds a named orchestration **strategy** to a gateway plus data-only `params`.

| Flow | Doc |
|---|---|
| `pay_now` — charge now (create + confirm a PaymentIntent) | [flows/pay-now.md](flows/pay-now.md) |
| `book_pay_later` — authorize a hold, capture or auto-void later | [flows/book-pay-later.md](flows/book-pay-later.md) |
| `deposit_balance` — deposit now, charge the balance off-session later | [flows/deposit-balance.md](flows/deposit-balance.md) |
| `hosted_checkout` — redirect to a gateway-hosted page, confirm async (shipped as `pay_link`) | [flows/hosted-checkout.md](flows/hosted-checkout.md) |
| `recurring` — subscriptions: first charge now, renew off-session (shipped as `subscription`) | [flows/recurring.md](flows/recurring.md) |
| `save_card` — tokenize a card with no money movement (SetupIntent) | [save-card.md](save-card.md) |

## Connect / marketplace (Stripe)

The first-class Stripe Connect surface — onboarding, charge models, money movement, refunds.

| Doc | What it covers |
|---|---|
| [connect/onboarding.md](connect/onboarding.md) | Account CRUD, hosted onboarding/login links, the lifecycle events. |
| [connect/choosing-a-charge-model.md](connect/choosing-a-charge-model.md) | Direct vs destination vs separate charges — when to use which. |
| [connect/money-movement.md](connect/money-movement.md) | Transfers, payouts, application-fee refunds (Wave 5). |
| [connect/refunds-on-connect.md](connect/refunds-on-connect.md) | The one refund authority across the three charge models. |
| [connect/webhooks.md](connect/webhooks.md) | The separate `/connect` webhook ingress + acct-prefixed dedupe. |

## Recipes

Task-oriented integration walkthroughs.

| Recipe | What it covers |
|---|---|
| [recipes/config-splitting.md](recipes/config-splitting.md) | Splitting `config/payments.php` across multiple files. |
| [recipes/cover-fees.md](recipes/cover-fees.md) | "Cover the fees" (donations) — grossing up the charge. |
| [recipes/env-and-tenancy-conventions.md](recipes/env-and-tenancy-conventions.md) | Env-var conventions & per-tenant credentials. |
| [recipes/installments.md](recipes/installments.md) | Installment payments (invoicing). |
| [recipes/marketplace-destination-charges.md](recipes/marketplace-destination-charges.md) | Marketplace split payments with first-class Connect. |

## Reference

| Doc | What it covers |
|---|---|
| [commands.md](commands.md) | The artisan command reference — `payments:install` (+ every flag & the SDK auto-install offer), `doctor`, `flows`, `status`, `config:diff`, `webhook:listen`, the backfills, and the `make:*` scaffolders. |
| [schema-modules.md](schema-modules.md) | The twelve opt-in universal-schema modules — the table each creates, its `PAYMENTS_SCHEMA_*` flag, and the feature/gateway that needs it. |
| [scheduling.md](scheduling.md) | The five scheduled safety-net jobs — what each does, the cadence to set, the deadlines they protect, and `schedule.auto_register`. |
| [events.md](events.md) | Every domain event — the core payment lifecycle plus the refund / dispute / customer / vault / connect / ingress families — when each fires and what it carries. |
| [model-traits.md](model-traits.md) | The Eloquent traits (`Payable` / `HasPayments`, `HasGatewayCustomer`, `HasPaymentMethods`, `HasConnectedAccount`) that wire an app model into the ledger. |
| [refunds.md](refunds.md) | The two refund surfaces — the byte-stable one-shot and the v2 `Payments::refunds()` lifecycle (row-first `uuid7`, reasons, cancel, listing). |
| [save-card.md](save-card.md) | The `save_card` SetupIntent flow and the confirm-kit `data-mode="setup"` wiring. |
| [customers.md](customers.md) | `Payments::customers()` — the customer surface + the payment-method vault. |
| [webhooks.md](webhooks.md) | The single webhook ingress — signature verify, dedupe, out-of-order & race safety, return-URL ingress. |
| [status-endpoint.md](status-endpoint.md) | The status endpoint and the frontend confirm kit contract. |
| [testing.md](testing.md) | Testing patterns and the payments fake. |
| [known-limitations.md](known-limitations.md) | Known limitations & the v2 roadmap. |
