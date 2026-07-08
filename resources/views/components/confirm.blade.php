{{--
    <x-payments::confirm> — the frontend-kit Blade component (WAVE3_BRIEF item
    C). Framework-free: it renders a container carrying the data attributes
    resources/js/confirm.js's autoBind() scans for, plus (by default) loads
    that script as a module from the published asset path. No Stripe.js / gateway
    SDK is loaded here — that stays the app's choice; this component only wires
    the gateway-agnostic status-polling contract.

    Props:
      uuid        (required) the payment's public UUID.
      status-url  the payments:status endpoint URL for this payment
                   (defaults to `/payments/status/{uuid}` — the route the
                   integrator registers from routes/status.php).
      poll-interval  milliseconds between polls (default 3000).
      script      whether to emit the <script type="module"> tag that loads
                   confirm.js and calls autoBind() on DOMContentLoaded
                   (default true — set false if your build pipeline already
                   imports and calls autoBind() itself).
--}}
@props([
    'uuid',
    'statusUrl' => null,
    'pollInterval' => 3000,
    'script' => true,
])

<div
    data-payments-confirm
    data-uuid="{{ $uuid }}"
    data-status-url="{{ $statusUrl ?? url('/payments/status/'.$uuid) }}"
    data-poll-interval="{{ $pollInterval }}"
    {{ $attributes }}
>{{ $slot ?? '' }}</div>

@if ($script)
    @once
        <script type="module">
            import { autoBind } from "{{ asset('vendor/payments/confirm.js') }}";

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', () => autoBind());
            } else {
                autoBind();
            }
        </script>
    @endonce
@endif
