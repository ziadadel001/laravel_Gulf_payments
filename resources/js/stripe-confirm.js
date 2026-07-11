/**
 * gulf/payments — OPT-IN Stripe.js adapter for the framework-free confirm kit
 * (v2.1 item B-4). Zero build step, zero npm dependency: a plain ES module that
 * bridges the gateway-AGNOSTIC events resources/js/confirm.js emits to the two
 * Stripe.js client-confirm calls, so the browser SCA / 3DS leg of pay_now and
 * save_card is genuinely zero-code.
 *
 * The agnostic core (confirm.js) stays UNTOUCHED by design. On a required
 * client action it dispatches, on the [data-payments-confirm] element:
 *   - `payments:requires-action` for a charge  (client_secret is a pi_..._secret
 *      → stripe.confirmCardPayment), and
 *   - `payments:requires-setup`  for a save_card (client_secret is a seti_..._secret
 *      → stripe.confirmCardSetup).
 * This adapter listens for exactly those two events and calls the matching
 * Stripe.js method with the client_secret from `event.detail`.
 *
 * ── Publishable key ─────────────────────────────────────────────────────────
 * The key is your `config('payments.gateways.stripe.publishable')` value
 * (STRIPE_KEY). A static asset cannot read PHP config, so expose it to the page
 * in ONE of these (checked in order):
 *   1. the confirm element's `data-stripe-key` attribute,
 *   2. a `<meta name="payments-stripe-key" content="pk_...">` tag,
 *   3. `window.paymentsStripeKey`.
 *
 * ── Stripe.js ───────────────────────────────────────────────────────────────
 * Either load Stripe.js yourself before this module
 * (<script src="https://js.stripe.com/v3"></script>), or let this adapter
 * lazy-inject it on first use.
 *
 * ── Outcome events ──────────────────────────────────────────────────────────
 * After the Stripe confirm resolves, this adapter re-dispatches on the element
 * (bubbling) so your page can react / resume status polling:
 *   - `payments:stripe-confirmed` (detail = the Stripe result), or
 *   - `payments:stripe-error`     (detail = { message }).
 * The authoritative terminal state still arrives via webhooks + status polling;
 * these events are only the client-side confirm outcome.
 */

const STRIPE_JS_SRC = 'https://js.stripe.com/v3';

/**
 * Resolve the publishable key from (in order) the element's data-stripe-key
 * attribute, a <meta name="payments-stripe-key"> tag, or window.paymentsStripeKey.
 *
 * @param {Element} [el]
 * @returns {string|null}
 */
export function resolvePublishableKey(el) {
    const fromEl = el && typeof el.getAttribute === 'function' ? el.getAttribute('data-stripe-key') : null;
    if (fromEl) {
        return fromEl;
    }

    if (typeof document !== 'undefined') {
        const meta = document.querySelector('meta[name="payments-stripe-key"]');
        const content = meta ? meta.getAttribute('content') : null;
        if (content) {
            return content;
        }
    }

    if (typeof window !== 'undefined' && window.paymentsStripeKey) {
        return window.paymentsStripeKey;
    }

    return null;
}

/**
 * Ensure Stripe.js is present, lazy-injecting <script src="https://js.stripe.com/v3">
 * once if needed. Resolves with the global `Stripe` constructor.
 *
 * @returns {Promise<Function>}
 */
export function loadStripeJs() {
    if (typeof window !== 'undefined' && typeof window.Stripe === 'function') {
        return Promise.resolve(window.Stripe);
    }

    if (typeof document === 'undefined') {
        return Promise.reject(new Error('stripe-confirm: no document available to load Stripe.js.'));
    }

    return new Promise((resolve, reject) => {
        const done = () => {
            if (typeof window !== 'undefined' && typeof window.Stripe === 'function') {
                resolve(window.Stripe);
            } else {
                reject(new Error('stripe-confirm: Stripe.js loaded but window.Stripe is unavailable.'));
            }
        };
        const fail = () => reject(new Error('stripe-confirm: failed to load Stripe.js from ' + STRIPE_JS_SRC));

        const existing = document.querySelector('script[data-payments-stripe-js]');
        if (existing) {
            existing.addEventListener('load', done);
            existing.addEventListener('error', fail);
            return;
        }

        const script = document.createElement('script');
        script.src = STRIPE_JS_SRC;
        script.async = true;
        script.setAttribute('data-payments-stripe-js', '');
        script.addEventListener('load', done);
        script.addEventListener('error', fail);
        (document.head || document.documentElement).appendChild(script);
    });
}

/**
 * Run the correct Stripe.js confirm for a requires-action / requires-setup
 * event and re-dispatch the outcome. Exported for direct/manual wiring.
 *
 * @param {Element} el - the element the outcome events are dispatched on.
 * @param {object} detail - the CustomEvent detail from confirm.js (carries client_secret + mode).
 * @param {object} [options]
 * @param {string} [options.publishableKey] - overrides resolvePublishableKey(el).
 * @param {'payment'|'setup'} [options.mode] - overrides detail.mode.
 * @returns {Promise<object>} the Stripe result ({ paymentIntent } / { setupIntent } / { error }).
 */
export function confirmWithStripe(el, detail, options) {
    const opts = options || {};
    const secret = detail ? detail.client_secret : null;
    const mode = opts.mode || (detail && detail.mode) || 'payment';
    const key = opts.publishableKey || resolvePublishableKey(el);

    if (!secret) {
        const error = new Error('stripe-confirm: no client_secret in the event detail.');
        dispatchError(el, error);
        return Promise.reject(error);
    }

    if (!key) {
        const error = new Error('stripe-confirm: no Stripe publishable key found (data-stripe-key / meta / window.paymentsStripeKey).');
        dispatchError(el, error);
        return Promise.reject(error);
    }

    return loadStripeJs()
        .then((Stripe) => {
            const stripe = Stripe(key);

            // save_card confirms a SetupIntent (seti_ secret) with confirmCardSetup;
            // a charge confirms a PaymentIntent (pi_ secret) with confirmCardPayment.
            return mode === 'setup'
                ? stripe.confirmCardSetup(secret)
                : stripe.confirmCardPayment(secret);
        })
        .then((result) => {
            if (result && result.error) {
                dispatchError(el, new Error(result.error.message || 'Stripe confirmation failed.'));
                return result;
            }

            if (el && typeof el.dispatchEvent === 'function') {
                el.dispatchEvent(new CustomEvent('payments:stripe-confirmed', { detail: result, bubbles: true }));
            }

            return result;
        })
        .catch((error) => {
            dispatchError(el, error);
            throw error;
        });
}

function dispatchError(el, error) {
    if (el && typeof el.dispatchEvent === 'function') {
        el.dispatchEvent(new CustomEvent('payments:stripe-error', {
            detail: { message: error && error.message ? error.message : String(error) },
            bubbles: true,
        }));
    }
}

/**
 * Bind the Stripe.js confirm to a single [data-payments-confirm] element: on
 * `payments:requires-action` it runs confirmCardPayment, on
 * `payments:requires-setup` it runs confirmCardSetup.
 *
 * @param {Element} el
 * @param {object} [options] - forwarded to confirmWithStripe (publishableKey).
 * @returns {() => void} an unbind function.
 */
export function bindStripeConfirm(el, options) {
    if (!el || typeof el.addEventListener !== 'function') {
        return () => {};
    }

    const onAction = (event) => confirmWithStripe(el, event.detail, { ...options, mode: 'payment' });
    const onSetup = (event) => confirmWithStripe(el, event.detail, { ...options, mode: 'setup' });

    el.addEventListener('payments:requires-action', onAction);
    el.addEventListener('payments:requires-setup', onSetup);

    return () => {
        el.removeEventListener('payments:requires-action', onAction);
        el.removeEventListener('payments:requires-setup', onSetup);
    };
}

/**
 * Scan the DOM for `[data-payments-confirm]` elements (as rendered by
 * `<x-payments::confirm>`) and bind the Stripe.js confirm to each. Call this
 * once alongside confirm.js's autoBind().
 *
 * @param {ParentNode} [root=document]
 * @param {object} [options]
 * @returns {() => void} an unbind-all function.
 */
export function autoBindStripe(root, options) {
    const scope = root || (typeof document !== 'undefined' ? document : null);

    if (!scope) {
        return () => {};
    }

    const unbinders = [];
    scope.querySelectorAll('[data-payments-confirm]').forEach((el) => {
        unbinders.push(bindStripeConfirm(el, options));
    });

    return () => unbinders.forEach((unbind) => unbind());
}
