# Flow: `hosted_checkout`

**Strategy:** `hosted_checkout` (`Gulf\Payments\Flows\HostedCheckoutFlow`)
**Use it when:** you want the gateway to host the payment page — a redirect
e-commerce checkout, a pay-by-link, a donation page, an invoice — instead of
collecting card details in your own UI.

Most configs name the flow `pay_link` (the shipped key), but the flow name and
config key are free — point any `flows.*` block's `strategy` at
`hosted_checkout`.

## What it does

Calls the driver's `createCheckoutSession()` primitive, which builds the hosted
page and returns its URL as a `RedirectAction`. Integration collapses to
`redirect($pending->redirectUrl())`. Money-truth arrives **later**, out of band
— via the webhook (every gateway) and, for the return-confirming BNPL/redirect
gateways, a retrieve-verified browser return.

The flow stamps `ActionType::Redirect` on the action explicitly (a hosted
checkout is always a browser redirect, never a client-side SDK confirm) and
keeps the ledger row at **`Created`** while the redirect is pending — `Created`
is the only state from which every subsequent transition is legal.

## Config

```php
// config/payments.php → flows
'pay_link' => [
    'gateway' => 'stripe',            // or paymob | myfatoorah | tabby | tamara
    'strategy' => 'hosted_checkout',
    'params' => [
        'mode' => 'payment',          // payment | setup | subscription
        'success_url' => 'https://your-app.test/pay/success',
        'cancel_url' => 'https://your-app.test/pay/cancel',
        'product_name' => 'Order',    // line label on the hosted page
    ],
],
```

Required capabilities: `HostedCheckout`. A gateway that disclaims it
(`supports(Capability::HostedCheckout) === false`) makes this flow fail at
**boot** via `ConfigValidator`, never on a live charge.

### Params (`describeParams`)

| Param | Values | Default | Role |
| --- | --- | --- | --- |
| `mode` | `payment` \| `setup` \| `subscription` | `payment` | The hosted-session mode. `setup` collects a card with no charge; `subscription` starts a gateway-native subscription (Stripe Checkout). |
| `success_url` | string | — | Where the gateway returns the customer on success. **Your own app page** — the package registers no landing route for it. |
| `cancel_url` | string | — | Where the gateway returns the customer on cancel/abandon. |
| `product_name` | string | — | The product/line label shown on the hosted page. |

The success/cancel URLs point at **your** pages: the hosted page finishing is a
UX signal, not the money-moved truth (see [Confirmation](#confirmation)).

## Lifecycle

```
execute()                          → persist 'created' row, then createCheckoutSession()
   → Created + RedirectAction(url)  (row stays Created; redirect the browser)
        │
        ├─ hosted page completed   → Processing   (money NOT yet moved)
        ├─ underlying charge paid  → Succeeded     (PaymentSucceeded)
        └─ session expired         → Expired       (PaymentExpired)
```

For Stripe those transitions are `checkout.session.completed` → `Processing`,
`payment_intent.succeeded` → `Succeeded`, `checkout.session.expired` →
`Expired`. **`checkout.session.completed` is deliberately not treated as paid**
— the hosted step finishing is not the money moving; the linked
`payment_intent.succeeded` is. The GCC/BNPL gateways map their own hosted-step
and paid tokens onto the same `Processing` → `Succeeded` vocabulary.

> `Processing → Expired` is also a legal edge (as of v2.5.0) for Tamara's
> post-approval 72h authorise-expiry path — the pre-redirect row still belongs
> at `Created`.

## Fluent example

```php
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Data\Money;

$pending = Payments::flow('pay_link')
    ->charge(Money::of('300.00', 'SAR'))
    ->idempotencyKey($order->uuid)          // correlation + return-channel recovery
    ->returnUrl(route('checkout.return'))   // success/return target (per gateway)
    ->metadata(['order_id' => $order->id])
    ->for($order)
    ->execute();

return redirect($pending->redirectUrl());   // → the gateway hosted page
```

The terminal state is **not** synchronous — `$pending->status()` is `Created`
right after the redirect. The row reaches `Succeeded` when the confirmation
channel below fires.

## How each hosted-page gateway uses it

Every hosted-page gateway lights this flow up **config-only** — no custom
strategy class. The difference is only in the confirmation channel:

| Gateway | Redirect target | Confirmation |
| --- | --- | --- |
| **Stripe** | Stripe Checkout / pay-by-link (`cs_`, upgraded to `pi_` on completion) | **Webhook only** — Stripe does not implement return confirmation; the `/stripe/return` route 404s. See [gateways/stripe.md](../gateways/stripe.md#6-the-return-channel--webhook-authoritative-no-supportsreturnconfirmation). |
| **Paymob** | Unified Intention checkout page | Webhook **+** retrieve-confirmed browser return. See [gateways/paymob.md](../gateways/paymob.md). |
| **MyFatoorah** | Hosted KNET/mada/card/Apple-Pay page | Webhook **+** retrieve-confirmed browser return. See [gateways/myfatoorah.md](../gateways/myfatoorah.md). |
| **Tabby** | Hosted pay-in-4 page (lands `RequiresCapture`; manual capture) | Webhook **+** retrieve-confirmed browser return. See [gateways/tabby.md](../gateways/tabby.md). |
| **Tamara** | Hosted BNPL page (authorise seam, 72h) | Webhook **+** retrieve-confirmed browser return. See [gateways/tamara.md](../gateways/tamara.md). |

## Confirmation

Because money-truth is out of band, **a confirmation channel is required** for
`hosted_checkout` to reach `Succeeded`:

- **Webhook** (default, `webhooks.enabled = true`): the gateway's completion
  callback lands at `POST /payments/webhook/{gateway}` and advances the row.
  This is the authoritative channel for **every** gateway — see
  [webhooks.md](../webhooks.md).
- **Browser return** (`webhooks.return_url_enabled = true`): the four GCC/BNPL
  drivers implement `SupportsReturnConfirmation` — `GET
  /payments/webhook/{gateway}/return` re-retrieves the payment over TLS and
  collapses onto the webhook's dedupe slot (never trusting the raw query
  params). Stripe does not implement it (its `/return` 404s).
- **Poll** (`webhooks.enabled = false`): `ReconcilePendingPayments` polls
  `retrieve()` for rows stuck at `Created`/`Processing` past
  `idempotency.reuse_window` and applies the authoritative status through the
  same transitioner a webhook would use.

## Testing

```php
use Gulf\Payments\Facades\Payments;
use Gulf\Payments\Data\Money;

it('redirects to the hosted page', function () {
    $fake = Payments::fake();

    $pending = Payments::flow('pay_link')
        ->charge(Money::of('300.00', 'SAR'))
        ->returnUrl('https://app.test/return')
        ->execute();

    $fake->assertInitiated('pay_link');
    expect($pending->redirectUrl())->not->toBeNull();
    expect($pending->status()->value)->toBe('created');
});
```

Drive the async confirmation by delivering the gateway's completion webhook (the
gateway flow tests sign a genuine callback and assert the `Created → Processing
→ Succeeded` progression end to end).
