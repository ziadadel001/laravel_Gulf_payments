# Status endpoint — auth vs. ownership (Wave 4 follow-up #4)

`config('payments.http.status_endpoint')` is an **opt-in, disabled-by-default**
JSON endpoint (`GET {prefix}/{uuid}`, default prefix `payments/status`) that
returns a payment's status, `requires_action`, `client_secret` and
`redirect_url` — exactly what a front-end confirmation flow needs, and (when
the `audit` schema module is installed) a redacted transition timeline.

Core never ships an unauthenticated money-data route: the endpoint refuses to
register unless its configured middleware list includes an app-named auth
guard, and the shipped default is:

```php
'http' => [
    'status_endpoint' => [
        'enabled' => env('PAYMENTS_STATUS_ENDPOINT', false),
        'middleware' => ['web', 'auth'],
        'prefix' => 'payments/status',
    ],
],
```

## Auth is not ownership

`['web', 'auth']` proves the request comes from **some** logged-in user — it
does **not** prove that user is allowed to see *this particular* payment. The
route resolves a payment purely by its `{uuid}` path segment, so with only the
bare default middleware, **any authenticated user can read any other user's
payment status** by guessing/enumerating a UUID — including a live
`client_secret` for a row currently `RequiresAction`. `Str::orderedUuid()` is
time-prefixed (narrower entropy than a random v4), which makes this marginally
easier to enumerate for high-volume integrations, though guessing a valid UUID
is still impractical at scale — the real risk is a leaked/logged/shared link,
not brute force.

This is only a real exposure for **multi-user** apps where payments belong to
different owners. A single-tenant admin tool, or an app where every
authenticated user is trusted to see every payment, has no IDOR surface here
and can safely ship the bare default.

## The fix: add an ownership/authorization gate

For any multi-user app, add a gate to the middleware list — the route accepts
arbitrary additional middleware:

```php
'http' => [
    'status_endpoint' => [
        'enabled' => true,
        'middleware' => ['web', 'auth', 'can:view,payment'],
        'prefix' => 'payments/status',
    ],
],
```

That requires a policy/gate resolving the payment by its route-bound `{uuid}`,
e.g.:

```php
// AuthServiceProvider (or a dedicated PaymentPolicy)
Gate::define('view-payment', function (User $user, string $uuid) {
    $payment = Payment::query()->where('uuid', $uuid)->first();

    return $payment !== null && $payment->subject_type === User::class
        && (int) $payment->subject_id === $user->id;
});
```

Adjust the ownership predicate to however your app models "who owns this
payment" (`subject()` morph, a tenant column, a related order/booking, ...) —
the package cannot express this for you since ownership is a business
decision, not something the frozen `GatewayDriver`/`PaymentRecord` contracts
encode.

## `payments:doctor` catches the bare-default footgun

The `status_endpoint_auth` doctor rule (`src/Diagnostics/Rules/StatusEndpointAuthRule.php`)
WARNS whenever the endpoint is enabled with **exactly** the shipped
`['web', 'auth']` middleware and nothing else — the signature of a team that
flipped the flag on without adding a gate:

```
$ php artisan payments:doctor
  status_endpoint_auth   WARNING   The status endpoint is enabled with only
                                    ['web','auth'] middleware — any
                                    authenticated user can read ANY other
                                    payment (including a live requires_action
                                    client_secret) by uuid. Add an
                                    ownership/authorization gate to
                                    config('payments.http.status_endpoint.middleware') ...
```

It never errors (a single-tenant app has no IDOR surface to flag) and it stays
silent the moment the middleware list contains anything beyond the bare
default — that is a heuristic, not proof an ownership check is correct, so
review your own gate's logic regardless of what doctor reports.
