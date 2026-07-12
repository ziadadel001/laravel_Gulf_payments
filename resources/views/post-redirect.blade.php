{{--
    payments::post-redirect — a gateway-AGNOSTIC renderer for a RedirectPost next-action
    (ActionType::RedirectPost). A form-POST-redirect gateway (Amazon Payment Services is the
    first) returns a RedirectAction{method:'POST', parameters, type: RedirectPost} instead of
    a GET URL; redirect()->away($url) is INSUFFICIENT for it (a bare GET to the checkout host
    renders an error, not a payment page). Render THIS view instead:

        $pending = Payments::flow('hosted_checkout')->charge($amount)->for($order)->execute();
        $action  = $pending->action();

        return $action?->type === \Gulf\Payments\Enums\ActionType::RedirectPost
            ? view('payments::post-redirect', ['action' => $action])   // form-POST gateways (APS)
            : redirect()->away($pending->redirectUrl());                // every GET-redirect gateway

    It auto-submits the escaped hidden-input form on load; the <noscript> button is the
    no-JavaScript fallback. Blade {{ }} escaping is the XSS guard — the values are our own
    signed fields, but they are escaped anyway.

    @var \Gulf\Payments\Data\RedirectAction $action
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Redirecting to payment…</title>
</head>
<body>
    <form id="gulf-payments-post-redirect" method="{{ $action->method }}" action="{{ $action->url }}">
        @foreach ($action->parameters as $name => $value)
            <input type="hidden" name="{{ $name }}" value="{{ $value }}">
        @endforeach
        <noscript>
            <p>Redirecting you to complete your payment…</p>
            <button type="submit">Continue to payment</button>
        </noscript>
    </form>
    <script>document.getElementById('gulf-payments-post-redirect').submit();</script>
</body>
</html>
