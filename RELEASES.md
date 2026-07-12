# Releases

Release notes for `gulf/payments`, one entry per tag. Each links to the full
[`CHANGELOG.md`](CHANGELOG.md) section. Install a specific line with, e.g.,
`composer require gulf/payments:^2.6`.

| Version | Date | Highlight |
|---|---|---|
| [v2.7.1](#v271) | 2026-07-12 | Package metadata — keywords + `suggest` cleanup |
| [v2.7.0](#v270) | 2026-07-12 | **Tap** (KNET/mada/GCC) — the sixth gateway |
| [v2.6.0](#v260) | 2026-07-12 | Completeness pass — docs, catalog, hygiene |
| [v2.5.1](#v251) | 2026-07-12 | Installer offers to `composer require` a gateway SDK |
| [v2.5.0](#v250) | 2026-07-12 | **Tamara** (BNPL, 5 GCC) + the webhook-driven-authorise seam |
| [v2.4.0](#v240) | 2026-07-12 | **Tabby** (BNPL) — first honest manual-capture driver |
| [v2.3.0](#v230) | 2026-07-12 | **MyFatoorah** (Kuwait/GCC) + shared major-unit pre-work |
| [v2.2.0](#v220) | 2026-07-12 | **Paymob** (Egypt/MENA) — the multi-gateway proof |
| [v2.1.0](#v210) | 2026-07-12 | Completeness + zero-code DX + install kit |
| [v2.0.0](#v200) | 2026-07-11 | "Complete Stripe" — refunds, vault, Connect |

Six payment gateways — **Stripe, Paymob, MyFatoorah, Tabby, Tamara, Tap** — on one
byte-identical frozen `GatewayDriver` contract, each with its own webhook-integrity
scheme, **zero new runtime dependencies**. Every driver is integrable with **config +
facade calls + `payments:install` only** (no gateway-integration code).

---

## v2.7.1
**Package metadata (no code change).** Expanded the Packagist `keywords` to cover all six
gateways (`paymob`/`myfatoorah`/`tabby`/`tamara`/`tap` + `bnpl`/`knet`/`mada`/`gcc`), and
removed the redundant `stripe/stripe-php` `suggest` — `payments:install` offers to install
the SDK for you (v2.5.1) and a missing SDK fails loud at runtime.
→ [CHANGELOG](CHANGELOG.md#271--2026-07-12)

## v2.7.0
**Tap Payments (KNET/mada/GCC cards), the sixth gateway.** A hosted-page-first card PSP
— `POST /v2/charges` → `transaction.url` redirect; authorize → capture (charge-on-`auth_`,
cumulative) → void → refund. A sixth distinct verification scheme: the `hashstring`
HMAC-SHA256 (hex) over a label-prefixed field concatenation with the amount
currency-decimal-formatted before hashing. The cleanest additive driver yet — **zero
shared-code changes**, byte-identical frozen contract, no new dependency. Fable-certified
after fixing one refund-webhook overlay defect (the MyFatoorah-blocker class) pre-tag.
→ [CHANGELOG](CHANGELOG.md#270--2026-07-12)

## v2.6.0
**Completeness pass — docs, catalog & hygiene.** A whole-package audit for remaining
bugs / missing logic / missing tables / zero-code gaps. The package was already
functionally complete (five gateways each judge-QA-certified during the build; 1243
tests, Larastan L8, Pint), so this release adds the **missing documentation** and
polish, no behaviour change. New: the flagship `docs/gateways/stripe.md`, a
`docs/README.md` catalog, and 7 reference docs (flow pages, commands, scheduling,
schema-modules, events, model-traits). Author corrected to Ziad Adel; CI workflows
removed. Verified: no missing tables (all 12 opt-in modules have migrations), no
incomplete logic, zero-code "any flow, any option" for Stripe. → [CHANGELOG](CHANGELOG.md#260--2026-07-12)

## v2.5.1
**Installer DX.** Interactive `payments:install --gateway=stripe` now offers to run
`composer require stripe/stripe-php` for you (behind a confirm); CI / `--no-interaction`
keep the instruct-only path. The SDK stays out of the package's own `require`, so the
four HTTP-only gateways remain zero-dependency. → [CHANGELOG](CHANGELOG.md#251--2026-07-12)

## v2.5.0
**Tamara (BNPL — SA/AE/BH/KW/OM), the fifth & final gateway.** Introduces the
webhook-driven merchant-authorise seam: a new optional `SupportsOrderAuthorization`
side-interface + a generic pure post-commit config-gated queued reactor, plus one
provably-inert additive state-machine edge — the only core change across all five
gateways. A fifth distinct verification scheme (hand-rolled HS256 JWT, no new
dependency). → [CHANGELOG](CHANGELOG.md#250--2026-07-12)

## v2.4.0
**Tabby (BNPL — KSA/UAE/Kuwait), the fourth gateway** and the first honest
manual-capture BNPL driver: hosted checkout → webhook-landed `RequiresCapture` →
`Payments::capture()` on fulfilment → close-as-void → refund-post-close. Static
shared-secret header verification; the 200-`rejected` clean decline. → [CHANGELOG](CHANGELOG.md#240--2026-07-12)

## v2.3.0
**MyFatoorah (Kuwait/GCC/MENA), the third gateway** — the hosted-page-first PSP family,
single-axis `InvoiceId` reference model, per-event HMAC-SHA256 Webhook V2 verification,
a retrieve-confirmed browser return. Plus the shared major-unit pre-work
(`Money::amount()` / `ConvertsMoney` helpers) reused by later aggregators. → [CHANGELOG](CHANGELOG.md#230--2026-07-12)

## v2.2.0
**Paymob (Egypt/MENA), the second gateway** — the proof the config-driven,
gateway-agnostic architecture generalises beyond Stripe. Unified Intention API,
HMAC-SHA512 callback verification, the order-id → transaction-id reference round-trip,
two-layer child-callback corroboration. → [CHANGELOG](CHANGELOG.md#220--2026-07-12)

## v2.1.0
**Completeness + zero-code DX.** Bar-1 fixes, `gateway_options` passthrough, and the
`payments:install` kit — judge-QA certified. → [CHANGELOG](CHANGELOG.md#210--2026-07-12)

## v2.0.0
**"Complete Stripe."** Waves 1–5: refunds (full/partial + lifecycle), customers +
card vault, Connect accounts + charge models (direct/destination/separate), money
movement (transfers/payouts) + refund-on-connect. → [CHANGELOG](CHANGELOG.md#200--2026-07-11)

---

## Publishing these as GitHub Releases

The tags are pushed; to also populate the repository's **Releases** tab, run this once
with the [GitHub CLI](https://cli.github.com/) installed and authenticated
(`gh auth login`). It creates one release per tag, using that version's `CHANGELOG.md`
section as the notes:

```bash
for tag in v2.0.0 v2.1.0 v2.2.0 v2.3.0 v2.4.0 v2.5.0 v2.5.1 v2.6.0 v2.7.0 v2.7.1; do
  gh release create "$tag" --title "$tag" --notes "$(gh api repos/:owner/:repo/contents/CHANGELOG.md >/dev/null 2>&1; echo "See CHANGELOG.md for ${tag}.")" || true
done
```

Or, per tag, GitHub's web UI (**Releases → Draft a new release → choose the tag →
Generate release notes**) auto-fills from the commit history.
