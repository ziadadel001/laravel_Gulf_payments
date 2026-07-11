# Connect — choosing a charge model

> v2.0.0 **Wave 4** — the three Stripe Connect **charge models** as fluent builder
> verbs on the existing flows. Money-movement ops (transfers, payouts,
> application-fee refunds) and the full refund-on-connect matrix are **Wave 5**.

A Connect charge is the **same `PaymentIntent` lifecycle** as an ordinary charge
(`pay_now` / `book_pay_later` / `pay_link`) — only the request params differ, and
they are chosen at **runtime** by a builder verb. There are **no new flow classes**
and **no new driver interface method**: the verb assembles a `Data\ConnectContext`
that rides the trailing-nullable `FlowContext.$connect` into the **frozen**
`createIntent()` / `authorize()` primitives. With no verb, `$connect` is `null` and
the charge is **byte-identical** to a platform charge.

## The three models at a glance

| | `->directTo($acct, $fee)` | `->onBehalfOf($acct, $transferTo, $fee?)` | `->transferGroup($group)` |
| --- | --- | --- | --- |
| **Model** | Direct charge | Destination charge | Separate charges + transfers |
| **Where the `pi_` lives** | **ON the connected account** | On the **platform** | On the **platform** |
| **Merchant-of-record** | The **seller** | The **platform** | The **platform** |
| **Stripe-Account header** | **Yes** (targets the seller) | **No** | **No** |
| **Params emitted** | `application_fee_amount` | `transfer_data[destination]` (+ optional `amount`) + `on_behalf_of` + `application_fee_amount` | `transfer_group` (tag only) |
| **`payments.connected_account_id` persisted** | **Yes** (for header replay) | No (the `pi_` is on the platform) | No |
| **The transfer itself** | n/a (funds are the seller's) | Stripe moves funds automatically | A **Wave-5** `Payments::connect()->transfer()` op |

The `Stripe-Account` header **always rides the platform API key** — the connected
account id is a header, never a swapped secret, so a seller scope can never leak
platform credentials.

## Direct charge — `->directTo()`

The customer pays the **seller**; the `PaymentIntent` is created **on the connected
account**; the platform takes an application fee. The seller is merchant-of-record
(the charge appears on their statement; they own disputes/refunds).

```php
use Gulf\Payments\Data\Money;
use Gulf\Payments\Facades\Payments;

Payments::flow('pay_now')
    ->charge(Money::of('100.00', 'USD'))
    ->directTo('acct_seller123', Money::of('10.00', 'USD'))  // $10 platform fee
    ->execute();
```

Emitted: `application_fee_amount = 1000` + the `Stripe-Account: acct_seller123`
header. The row persists `connected_account_id = acct_seller123` so a later
capture / void / refund / retrieve / reconcile can **replay** the header (the `pi_`
lives on the connected account, so follow-ups must be scoped to it). The
charge-creation idempotency key is also **acct-dimensioned** by
`GatewayManager::effectiveIdempotencyKey`, so two sellers' same underlying key never
share a global key.

## Destination charge — `->onBehalfOf()`

The customer pays the **platform**; the `PaymentIntent` lives **on the platform**;
Stripe automatically transfers the settled amount to the connected account. The
platform is merchant-of-record.

```php
Payments::flow('pay_now')
    ->charge(Money::of('100.00', 'USD'))
    ->onBehalfOf(
        'acct_seller123',
        transferTo: Money::of('90.00', 'USD'),  // amount routed to the seller (optional)
        fee: Money::of('10.00', 'USD'),          // application fee retained (optional)
    )
    ->execute();
```

Emitted: `transfer_data[destination] = acct_seller123` (+ `transfer_data[amount] = 9000`
when `transferTo` is given) + `on_behalf_of = acct_seller123` +
`application_fee_amount = 1000`. **No `Stripe-Account` header** and
`connected_account_id` is **not** persisted — the `pi_` is on the platform, so no
header replay is ever needed. `on_behalf_of` makes the charge settle in the seller's
country/currency and present their statement descriptor.

## Separate charges + transfers — `->transferGroup()`

A **normal platform charge**, only **tagged** with a `transfer_group`. In Wave 4 this
just stamps the tag; **creating the transfer** to a connected account is a Wave-5
orchestration op (`Payments::connect()->transfer()`, using the charge's `ch_` as the
`source_transaction` + the same `transfer_group`).

```php
Payments::flow('pay_now')
    ->charge(Money::of('100.00', 'USD'))
    ->transferGroup('order_9021')   // tag only; the transfer op is Wave 5
    ->execute();
```

Emitted: `transfer_group = order_9021`, no header, no `application_fee_amount` — an
otherwise ordinary platform charge.

## Holds work too

The verbs compose onto **any** flow. A direct-charge **hold** authorizes on the
connected account:

```php
Payments::flow('book_pay_later')
    ->hold(Money::of('100.00', 'USD'))
    ->directTo('acct_seller123', Money::of('10.00', 'USD'))
    ->execute();
```

## Refunds (forward-ref to Wave 5)

Refunding a **direct** charge routes through the enriched `Payments::refunds()`
surface, which reads the persisted `connected_account_id` and sends the refund
**with the `Stripe-Account` header**:

```php
Payments::refunds()->of($paymentUuid)->execute();   // reads connected_account_id → header replayed
```

The **full** refund-on-connect matrix — destination refunds with
`reverse_transfer` + `refund_application_fee`, separate-charge clawback via
`reverseTransfer()`, and the `fr_`/`trr_` attributes — is **Wave 5**
(`docs/connect/refunds-on-connect.md`). In Wave 4 the enabling column ships and the
direct-charge refund header replay is live.

## Boot-time capability check

When a flow is marked **connect-capable** (it carries a `connect` block), the
boot-time `ConfigValidator` asserts the resolved driver supports the matching
`Capability` (`DirectCharge` / `DestinationCharge`) — so a misconfigured marketplace
flow fails **on deploy**, not on the first split charge. The block is pure
capability **metadata**; the model is still chosen at runtime by the verb.

```php
'flows' => [
    'marketplace' => [
        'gateway'  => 'stripe',
        'strategy' => 'payment_intent',
        'connect'  => ['model' => 'direct'],   // requires Capability::DirectCharge on the driver
    ],
],
```

Omit `model` (or set anything else) to require **both** `DirectCharge` **and**
`DestinationCharge` (the flow may use either verb at runtime).

## Webhooks

A direct-charge `payment_intent.*` / `charge.*` event is delivered on the **connect**
stream (`POST {prefix}/{gateway}/connect`) with a top-level `account`. It flows
through the **unchanged** `findByReference(pi_)` pipeline — a `pi_` is globally
unique, so the lookup needs no account disambiguation — and the matched row's
persisted `connected_account_id` supplies the header for any follow-up. See
[`docs/connect/webhooks.md`](webhooks.md).
