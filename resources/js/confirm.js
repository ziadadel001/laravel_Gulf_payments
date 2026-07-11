/**
 * gulf/payments frontend kit — framework-free confirmation helper (WAVE3_BRIEF
 * item C). Zero dependencies, zero build step: a plain ES module.
 *
 * It consumes exactly the JSON body the package's opt-in status endpoint
 * returns (src/Http/Controllers/PaymentStatusController.php):
 *
 *   { uuid, status, requires_action, client_secret, redirect_url, timeline? }
 *
 * The requires_action / client_secret / redirect_url shape is gateway-agnostic
 * by design (it mirrors Data\RedirectAction) — the SAME handler works for a
 * Stripe 3DS client-side confirm (client_secret) and a hosted redirect
 * (redirect_url), and every future gateway that reuses RedirectAction.
 *
 * This module never assumes a specific gateway SDK: when client_secret is
 * present, hand it to your own gateway JS (e.g. Stripe.js's
 * confirmCardPayment) via the onRequiresAction callback. When redirect_url is
 * present the default behaviour is a full-page redirect.
 *
 * v2.0.0 Wave 2 (save_card): a SetupIntent-backed save_card row confirms a
 * seti_..._secret with a DIFFERENT Stripe.js call than a charge —
 * stripe.confirmCardSetup(), NOT stripe.confirmCardPayment(). A
 * `<x-payments::confirm data-mode="setup">` marks such an element; autoBind()
 * surfaces that mode on the requires-action CustomEvent (detail.mode) and, for
 * setup mode, dispatches a distinct `payments:requires-setup` event so app code
 * calls confirmCardSetup for the seti_ secret. The polling contract itself is
 * gateway-agnostic and identical for both modes.
 */

/**
 * Poll the status endpoint until the payment reaches a terminal-for-the-UI
 * outcome (succeeded/failed/refunded/canceled/expired) or requires a client
 * action, calling the matching callback exactly once.
 *
 * @param {object} options
 * @param {string} options.statusUrl - the payments:status endpoint URL for this payment.
 * @param {number} [options.pollIntervalMs=3000]
 * @param {number} [options.maxAttempts=40] - safety ceiling (~2 minutes at the default interval).
 * @param {(body: object) => void} [options.onStatus] - called on every successful poll, before routing.
 * @param {(body: object) => void} [options.onRequiresAction] - client_secret / redirect_url present.
 * @param {(body: object) => void} [options.onSucceeded]
 * @param {(body: object) => void} [options.onFailed] - failed/canceled/expired.
 * @param {(error: Error) => void} [options.onError]
 * @param {typeof fetch} [options.fetchImpl]
 * @returns {{ stop: () => void }}
 */
export function confirmPayment(options) {
    const {
        statusUrl,
        pollIntervalMs = 3000,
        maxAttempts = 40,
        onStatus,
        onRequiresAction,
        onSucceeded,
        onFailed,
        onError,
        fetchImpl = typeof fetch === 'function' ? fetch : null,
    } = options;

    if (!statusUrl) {
        throw new Error('confirmPayment(): options.statusUrl is required.');
    }

    if (!fetchImpl) {
        throw new Error('confirmPayment(): no fetch implementation available; pass options.fetchImpl.');
    }

    const TERMINAL_FAILED = ['failed', 'canceled', 'expired'];
    const TERMINAL_SUCCEEDED = ['succeeded', 'refunded', 'partially_refunded'];

    let attempts = 0;
    let stopped = false;
    let timer = null;

    function stop() {
        stopped = true;
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
        }
    }

    function poll() {
        if (stopped) {
            return;
        }

        attempts += 1;

        fetchImpl(statusUrl, { headers: { Accept: 'application/json' } })
            .then((response) => {
                if (!response.ok) {
                    throw new Error('payments status endpoint responded with HTTP ' + response.status);
                }

                return response.json();
            })
            .then((body) => {
                if (stopped) {
                    return;
                }

                if (typeof onStatus === 'function') {
                    onStatus(body);
                }

                if (body.requires_action) {
                    stop();
                    if (typeof onRequiresAction === 'function') {
                        onRequiresAction(body);
                    } else if (body.redirect_url) {
                        window.location.assign(body.redirect_url);
                    }

                    return;
                }

                if (TERMINAL_SUCCEEDED.includes(body.status)) {
                    stop();
                    if (typeof onSucceeded === 'function') {
                        onSucceeded(body);
                    }

                    return;
                }

                if (TERMINAL_FAILED.includes(body.status)) {
                    stop();
                    if (typeof onFailed === 'function') {
                        onFailed(body);
                    }

                    return;
                }

                if (attempts >= maxAttempts) {
                    stop();
                    if (typeof onError === 'function') {
                        onError(new Error('payments status polling gave up after ' + attempts + ' attempt(s).'));
                    }

                    return;
                }

                timer = setTimeout(poll, pollIntervalMs);
            })
            .catch((error) => {
                if (stopped) {
                    return;
                }

                if (typeof onError === 'function') {
                    onError(error);
                } else {
                    stop();
                }
            });
    }

    poll();

    return { stop };
}

/**
 * Scan the DOM for `[data-payments-confirm]` elements (as rendered by
 * `<x-payments::confirm>`) and wire the default confirmPayment() behaviour:
 * dispatches a `payments:requires-action` CustomEvent (detail = the status
 * body) on the element so app code can hand client_secret to its own gateway
 * SDK, and `payments:succeeded` / `payments:failed` on completion.
 *
 * @param {ParentNode} [root=document]
 */
export function autoBind(root) {
    const scope = root || (typeof document !== 'undefined' ? document : null);

    if (!scope) {
        return;
    }

    scope.querySelectorAll('[data-payments-confirm]').forEach((el) => {
        const statusUrl = el.getAttribute('data-status-url');

        if (!statusUrl) {
            return;
        }

        const pollIntervalMs = Number(el.getAttribute('data-poll-interval') || 3000);

        // v2.0.0 Wave 2: 'setup' marks a save_card (SetupIntent) element whose
        // seti_ secret must be confirmed with stripe.confirmCardSetup, not
        // confirmCardPayment. Defaults to 'payment' (a normal charge) so existing
        // elements are byte-identical.
        const mode = el.getAttribute('data-mode') || 'payment';

        confirmPayment({
            statusUrl,
            pollIntervalMs,
            onRequiresAction: (body) => {
                const detail = { ...body, mode };

                // For a save_card element, surface a DISTINCT requires-setup event so
                // app code calls stripe.confirmCardSetup(client_secret) rather than
                // confirmCardPayment(client_secret) on the seti_ secret.
                const eventName = mode === 'setup' ? 'payments:requires-setup' : 'payments:requires-action';
                el.dispatchEvent(new CustomEvent(eventName, { detail, bubbles: true }));

                if (!body.client_secret && body.redirect_url) {
                    window.location.assign(body.redirect_url);
                }
            },
            onSucceeded: (body) => {
                el.dispatchEvent(new CustomEvent('payments:succeeded', { detail: body, bubbles: true }));
            },
            onFailed: (body) => {
                el.dispatchEvent(new CustomEvent('payments:failed', { detail: body, bubbles: true }));
            },
            onError: (error) => {
                el.dispatchEvent(new CustomEvent('payments:error', { detail: { message: error.message }, bubbles: true }));
            },
        });
    });
}
