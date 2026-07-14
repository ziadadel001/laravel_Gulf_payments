<?php

declare(strict_types=1);

use Gulf\Payments\Gateways\Stripe\StripeGateway;
use Gulf\Payments\Models\Payment;
use Gulf\Payments\Repositories\EloquentPaymentRepository;

return [

    /*
    |--------------------------------------------------------------------------
    | Default flow
    |--------------------------------------------------------------------------
    |
    | The flow used when Payments::flow() is called without a name. Must be a
    | key present in the 'flows' array below. Ships as 'pay_now'.
    |
    */

    'default' => env('PAYMENTS_DEFAULT_FLOW', 'pay_now'),

    /*
    |--------------------------------------------------------------------------
    | Preset
    |--------------------------------------------------------------------------
    |
    | An optional business preset (ecommerce | saas | bookings | donations |
    | invoicing | gulf) that pre-fills sensible flow/param/currency defaults as a
    | FLOOR — anything you set in this file always wins over the preset. Leave
    | null to configure everything explicitly. `payments:install --preset=<key>`
    | prints the fragment it would apply.
    |
    */

    'preset' => env('PAYMENTS_PRESET'),

    /*
    |--------------------------------------------------------------------------
    | Money
    |--------------------------------------------------------------------------
    |
    | brick/money is the ISO-4217 source of truth for currency precision. The
    | default currency is used when a builder omits an explicit currency.
    |
    */

    'money' => [
        'default_currency' => env('PAYMENTS_CURRENCY', 'USD'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Idempotency
    |--------------------------------------------------------------------------
    |
    | The payments.idempotency_key unique column is the durable source of truth
    | for de-duplication (see the migration). 'enabled' controls whether the
    | manager auto-mints a UUIDv7 key when the app supplies none; even when
    | disabled the DB unique index still applies (dedup is never fully off).
    | 'reuse_window' (seconds) is the inactivity threshold ReconcilePendingPayments
    | waits before polling a stuck non-terminal row from the gateway.
    |
    */

    'idempotency' => [
        'enabled' => env('PAYMENTS_IDEMPOTENCY', true),
        'reuse_window' => 86400,
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhooks
    |--------------------------------------------------------------------------
    |
    | A single package route POST {prefix}/{gateway} ingests, verifies and
    | de-duplicates gateway callbacks. When 'enabled' is false the reconcile /
    | poll path becomes the confirmation mechanism for flows.
    |
    */

    'webhooks' => [
        'enabled' => env('PAYMENTS_WEBHOOKS', true),
        'prefix' => 'payments/webhook',
        'middleware' => ['api'],
        'tolerance' => 300,
        // Redirect-first gateways (PayPal, Tap/PayTabs/Moyasar) confirm via a
        // browser GET return. DISABLED by default; enables GET {prefix}/{gateway}/return
        // for drivers implementing Contracts\SupportsReturnConfirmation.
        'return_url_enabled' => env('PAYMENTS_RETURN_URL', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Persistence
    |--------------------------------------------------------------------------
    |
    | The owned 'payments' ledger is on by default. Setting 'enabled' to false
    | selects a stateless repository, but the DB unique idempotency index still
    | enforces de-duplication. The repository and model are swappable seams.
    |
    */

    'persistence' => [
        'enabled' => env('PAYMENTS_PERSISTENCE', true),
        'connection' => env('PAYMENTS_DB_CONNECTION'),
        'repository' => EloquentPaymentRepository::class,
        'model' => Payment::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Tenancy
    |--------------------------------------------------------------------------
    |
    | Optional resolver (implements Gulf\Payments\Contracts\TenantResolver) for
    | per-request credential resolution. null selects the single-tenant fast
    | path.
    |
    */

    'tenancy' => [
        'resolver' => env('PAYMENTS_TENANCY_RESOLVER'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Optional schema modules
    |--------------------------------------------------------------------------
    |
    | Opt-in universal data-model modules. Each is DUAL-gated: this flag AND the
    | table actually existing (SchemaFeatures memoizes Schema::hasTable), so a
    | flag with no migration is a silent no-op, never a fatal. Publish a module's
    | migrations with `php artisan payments:install --with=<module>` (or --full).
    | With every flag false (the default) the package runs on the 2 base tables
    | and makes zero extra queries.
    |
    */

    'schema' => [
        'customers' => env('PAYMENTS_SCHEMA_CUSTOMERS', false),
        'vault' => env('PAYMENTS_SCHEMA_VAULT', false),
        'refunds' => env('PAYMENTS_SCHEMA_REFUNDS', false),
        'disputes' => env('PAYMENTS_SCHEMA_DISPUTES', false),
        'line_items' => env('PAYMENTS_SCHEMA_LINE_ITEMS', false),
        'ledger' => env('PAYMENTS_SCHEMA_LEDGER', false),
        'audit' => env('PAYMENTS_SCHEMA_AUDIT', false),
        'payouts' => env('PAYMENTS_SCHEMA_PAYOUTS', false),
        'fees' => env('PAYMENTS_SCHEMA_FEES', false),
        'subscriptions' => env('PAYMENTS_SCHEMA_SUBSCRIPTIONS', false),
        // v2.0.0 Wave 3 (Connect ACCOUNTS): maps a local owner to its per-gateway
        // Stripe Connect "acct_..." identity + mirrors the account.* onboarding
        // state. Publish with `payments:install --with=connected_accounts`.
        'connected_accounts' => env('PAYMENTS_SCHEMA_CONNECTED_ACCOUNTS', false),
        // v2.0.0 Wave 5 (Money movement): records platform->connected-account
        // transfers (tr_) + their reversals (trr_) for reconciliation. The
        // money-movement half of separate charges + transfers. Publish with
        // `payments:install --with=transfers`.
        'transfers' => env('PAYMENTS_SCHEMA_TRANSFERS', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Customers
    |--------------------------------------------------------------------------
    |
    | Behavior of the optional customers module (Payments::customers()).
    |
    | 'auto_resolve' (default false, opt-in): when true, a flow builder whose
    | ->for($owner) subject uses Concerns\HasGatewayCustomer and already has a
    | gateway customer ("cus_...") has that reference threaded into the charge
    | automatically when the builder set no explicit ->customer(). With it false
    | (the default) ->for() semantics are byte-identical to v2.0 — a charge never
    | silently attaches a customer you did not name. Requires the customers module.
    |
    */

    'customers' => [
        'auto_resolve' => env('PAYMENTS_CUSTOMERS_AUTO_RESOLVE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Disputes
    |--------------------------------------------------------------------------
    |
    | Behavior of the optional disputes module (payments:install --with=disputes).
    |
    | 'evidence_reminder_hours' (default 24): how many hours before a dispute's
    | evidence_due_by the RemindDisputeEvidence sweep flags it as due-soon. Wider
    | windows warn earlier. Only used when the dispute_reminder cron is scheduled.
    |
    */

    'disputes' => [
        'evidence_reminder_hours' => env('PAYMENTS_DISPUTE_EVIDENCE_REMINDER_HOURS', 24),
    ],

    /*
    |--------------------------------------------------------------------------
    | Logging
    |--------------------------------------------------------------------------
    |
    | Payment lifecycle lines (webhook received/unmatched/duplicate, transition
    | applied/rejected, sweep counts) go to this log channel; every context array
    | is passed through the Redactor first so no PAN/PII is ever written. If the
    | channel is undefined the package falls back to the default logger.
    |
    */

    'logging' => [
        'channel' => env('PAYMENTS_LOG_CHANNEL', 'payments'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Metrics
    |--------------------------------------------------------------------------
    |
    | Optional Gulf\Payments\Contracts\Metrics implementation for counters/gauges
    | at the payment choke points. null => a no-op NullMetrics (zero overhead).
    | Point 'driver' at a class the container can resolve to ship metrics to your
    | own backend (StatsD/Prometheus/etc.).
    |
    */

    'metrics' => [
        'driver' => env('PAYMENTS_METRICS_DRIVER'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Scheduling
    |--------------------------------------------------------------------------
    |
    | The three safety-net jobs (reconcile pending, expire holds, settle due
    | balances) are the app's responsibility to schedule. Set 'auto_register' to
    | true and the package registers them for you (withoutOverlapping) using the
    | crons below — otherwise add them to your own console schedule (see README).
    |
    */

    'schedule' => [
        'auto_register' => env('PAYMENTS_SCHEDULE_AUTO', false),
        'queue' => env('PAYMENTS_SCHEDULE_QUEUE'),
        'connection' => env('PAYMENTS_SCHEDULE_CONNECTION'),
        'reconcile' => ['cron' => null],
        'expire' => ['cron' => null],
        'settle' => ['cron' => null],
        'settle_subscriptions' => ['cron' => null],
        'dispute_reminder' => ['cron' => null],
    ],

    /*
    |--------------------------------------------------------------------------
    | Doctor thresholds
    |--------------------------------------------------------------------------
    |
    | Warning thresholds for the `php artisan payments:doctor --prod` health
    | checks (read-only). All optional; the defaults shown apply when omitted.
    |
    */

    'doctor' => [
        'thresholds' => [
            'webhook_lag_minutes' => 60,
            'stuck_minutes' => 120,
            'expiring_holds_window_minutes' => 60,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Flow-param validation
    |--------------------------------------------------------------------------
    |
    | Flows that implement Contracts\DescribesParams publish a param schema. When
    | 'strict_params' is true the boot-time ConfigValidator ERRORS on an unknown
    | or disallowed flow param (a typo like on_expiry => 'cancel'); otherwise such
    | issues are logged at debug. `payments:flows` prints each flow's schema.
    |
    */

    'validation' => [
        'strict_params' => env('PAYMENTS_STRICT_PARAMS', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Settlement retry ceiling
    |--------------------------------------------------------------------------
    |
    | Bounds off-session retries (deposit balances + subscription dunning) so a
    | permanently dead card doesn't retry forever. On exhaustion a
    | PaymentBalanceSettlementExhausted event fires. Hard declines
    | (lost_card/stolen_card/fraudulent) short-circuit immediately when
    | 'hard_decline_is_terminal' is true. (The deposit-balance ceiling additionally
    | needs the settle_attempts column, published by the subscriptions module.)
    |
    */

    'settlement' => [
        'max_attempts' => env('PAYMENTS_SETTLEMENT_MAX_ATTEMPTS', 6),
        'hard_decline_is_terminal' => env('PAYMENTS_SETTLEMENT_HARD_DECLINE_TERMINAL', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP — status endpoint
    |--------------------------------------------------------------------------
    |
    | An optional JSON endpoint the client polls for a payment's status /
    | next-action. DISABLED by default; when enabled its middleware MUST include
    | an auth guard (the package refuses to load an unauthenticated money-data
    | route). GET {prefix}/{uuid}. For MULTI-USER apps add an ownership gate too
    | (e.g. 'can:view,payment') — any authed user can otherwise read any payment's
    | client_secret by uuid. See docs/status-endpoint.md; payments:doctor warns.
    |
    */

    'http' => [
        'status_endpoint' => [
            'enabled' => env('PAYMENTS_STATUS_ENDPOINT', false),
            'middleware' => ['web', 'auth'],
            'prefix' => 'payments/status',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Gateways
    |--------------------------------------------------------------------------
    |
    | Each gateway names the driver CLASS ('driver') implementing GatewayDriver.
    | The class name is the open/closed extension seam — the container autowires
    | it. Adding a gateway = one driver class + one block here.
    |
    */

    'gateways' => [

        'stripe' => [
            'driver' => StripeGateway::class,
            'secret' => env('STRIPE_SECRET'),
            'publishable' => env('STRIPE_KEY'),
            'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),
            'api_version' => env('STRIPE_API_VERSION'),
            'timeout' => env('STRIPE_TIMEOUT', 30),

            // v2.0.0 Wave 3 (Connect): the SEPARATE signing secret for the Stripe
            // Connect webhook stream (Dashboard → Connect webhooks). It is DISTINCT
            // from webhook_secret above. When empty the POST {prefix}/{gateway}/connect
            // route does not register (payments:doctor warns if the connected_accounts
            // module is on but this is unset).
            'connect' => [
                'webhook_secret' => env('STRIPE_CONNECT_WEBHOOK_SECRET'),
            ],
        ],

        // 'paypal' => ['driver' => PayPalGateway::class, ...],

        // Paymob (Egypt / KSA / UAE / Oman) — the package's 2nd real driver
        // (hosted checkout + refunds + capture/void + browser-return ingress).
        // Shipped COMMENTED like the paypal stub: an opt-in template YOU activate by
        // uncommenting (`payments:install --gateway=paymob` writes the env keys + prints
        // setup notes, but never touches this block). Uncomment + fill the env keys to enable. Region IS the base URL; test vs live is the KEYS, not the
        // URL — so there is deliberately no test_mode flag.
        // 'paymob' => [
        //     'driver' => \Gulf\Payments\Gateways\Paymob\PaymobGateway::class,
        //     'secret_key' => env('PAYMOB_SECRET_KEY'),   // sk_test_/sk_live_ — intention + refund/void/capture
        //     'public_key' => env('PAYMOB_PUBLIC_KEY'),   // pk_ — checkout URL only
        //     'api_key' => env('PAYMOB_API_KEY'),         // LEGACY — retrieve()/inquiry only; optional
        //     'hmac_secret' => env('PAYMOB_HMAC_SECRET'), // Dashboard → Developers → Webhooks
        //     'base_url' => env('PAYMOB_BASE_URL', 'https://accept.paymob.com'),
        //     // Region base URLs: accept.paymob.com (EG) | ksa.paymob.com (SA) |
        //     // uae.paymob.com (AE) | oman.paymob.com (OM).
        //     'integration_ids' => [
        //         'card' => env('PAYMOB_INTEGRATION_CARD'),     // int; the default payment_methods entry
        //         'wallet' => env('PAYMOB_INTEGRATION_WALLET'), // optional; appended when set
        //     ],
        //     'timeout' => env('PAYMOB_TIMEOUT', 30),
        // ],

        // MyFatoorah (Kuwait / GCC / MENA aggregator — KNET, mada, cards, Apple Pay)
        // — the package's 3rd driver (hosted checkout + refunds + webhook/return
        // confirmation). Shipped COMMENTED like the paymob stub: an opt-in template YOU
        // activate by uncommenting (`payments:install --gateway=myfatoorah` writes the env
        // keys + setup notes, not this block). Uncomment + fill the env keys to enable. The API token is COUNTRY-SCOPED and the
        // base_url must match its country. Sandbox is a DIFFERENT HOST (apitest) — so
        // test vs live is the token AND the URL (there is deliberately no test_mode flag).
        // 'myfatoorah' => [
        //     'driver' => \Gulf\Payments\Gateways\MyFatoorah\MyFatoorahGateway::class,
        //     'api_token' => env('MYFATOORAH_API_TOKEN'),           // Bearer; portal → Integration Settings → API Key
        //     'webhook_secret' => env('MYFATOORAH_WEBHOOK_SECRET'), // portal → Webhook Settings (V2; mandatory)
        //     'base_url' => env('MYFATOORAH_BASE_URL', 'https://apitest.myfatoorah.com'),
        //     // Live hosts: KWT/BHR/JOR/OMN https://api.myfatoorah.com | UAE https://api-ae.myfatoorah.com
        //     // KSA https://api-sa.myfatoorah.com | QAT https://api-qa.myfatoorah.com | EGY https://api-eg.myfatoorah.com
        //     'timeout' => env('MYFATOORAH_TIMEOUT', 30),
        // ],

        // Tabby (BNPL — KSA / UAE / Kuwait) — the package's 4th driver (hosted checkout
        // + manual capture on fulfillment + close-as-void + refund-post-close + webhook/
        // return confirmation). Uses the `hosted_checkout` flow (point a flow block's
        // 'gateway' at 'tabby'). Shipped COMMENTED like the paymob/myfatoorah stubs: an
        // opt-in template YOU activate by uncommenting (`payments:install --gateway=tabby`
        // writes the env keys + setup notes, not this block). Uncomment + fill the env keys to enable. Environment is the KEY PREFIX
        // (sk_test_ / sk_live_) — same host either way. Region IS the base URL:
        // api.tabby.ai (UAE/KWT) vs api.tabby.sa (KSA).
        // 'tabby' => [
        //     'driver' => \Gulf\Payments\Gateways\Tabby\TabbyGateway::class,
        //     'secret_key' => env('TABBY_SECRET_KEY'),           // Bearer on every call
        //     'merchant_code' => env('TABBY_MERCHANT_CODE'),     // issued by your Tabby account manager
        //     // Webhook verification is a STATIC shared-secret header (not HMAC): you choose
        //     // BOTH the header name and the random value when registering the webhook with
        //     // Tabby; Tabby echoes them verbatim on every delivery.
        //     'webhook_secret' => env('TABBY_WEBHOOK_SECRET'),   // the header VALUE (generate a long random string)
        //     'webhook_secret_header' => env('TABBY_WEBHOOK_SECRET_HEADER', 'X-Tabby-Webhook-Secret'), // the header TITLE
        //     'base_url' => env('TABBY_BASE_URL', 'https://api.tabby.ai'), // KSA: https://api.tabby.sa
        //     // Currency allow-list — CONFIG DATA, not code (Tabby's documented enum is
        //     // AED/SAR/KWD; do not add others without confirming with Tabby).
        //     'currencies' => ['AED', 'SAR', 'KWD'],
        //     'timeout' => env('TABBY_TIMEOUT', 30),
        //     // One-time zero-code defaults: Tabby's checkout body requires buyer/order/
        //     // history/shipping data the package's FlowContext does not carry. Fill these
        //     // ~5 static lines ONCE; override per-charge via ->withGatewayOptions().
        //     'defaults' => [
        //         'buyer_email' => env('TABBY_DEFAULT_BUYER_EMAIL'),   // syntactically valid fallback email
        //         'buyer_phone' => env('TABBY_DEFAULT_BUYER_PHONE'),   // Tabby mask, e.g. 500000001
        //         'shipping' => ['city' => '', 'address' => '', 'zip' => ''],
        //         'registered_since' => null,   // null => now (ISO 8601)
        //         'loyalty_level' => 0,
        //         'item_title' => 'Order',
        //         'item_category' => 'general',
        //         'lang' => 'en',
        //     ],
        // ],

        // Tamara (BNPL — Saudi Arabia / UAE / Bahrain / Kuwait / Oman) — the package's
        // 5th and FINAL driver (hosted checkout + a webhook-driven merchant-authorise
        // seam + manual capture + cancel-as-void + post-capture refund + webhook/return
        // confirmation). Uses the `hosted_checkout` flow (point a flow block's 'gateway'
        // at 'tamara'). Shipped COMMENTED like the tabby/myfatoorah stubs: an opt-in
        // template YOU activate by uncommenting (`payments:install --gateway=tamara` writes
        // the env keys + setup notes, not this block).
        // Environment IS the host: sandbox api-sandbox.tamara.co (the default) vs
        // production api.tamara.co — set TAMARA_BASE_URL consciously for live.
        // 'tamara' => [
        //     'driver' => \Gulf\Payments\Gateways\Tamara\TamaraGateway::class,
        //     'api_token' => env('TAMARA_API_TOKEN'),                 // Bearer on every call
        //     // The Notification Token is the HS256 secret Tamara signs every webhook's
        //     // tamaraToken JWT with (issued beside the API Token in the Partners Portal).
        //     'notification_token' => env('TAMARA_NOTIFICATION_TOKEN'),
        //     'base_url' => env('TAMARA_BASE_URL', 'https://api-sandbox.tamara.co'),
        //     'currencies' => ['SAR', 'AED', 'BHD', 'KWD', 'OMR'],    // config DATA, fast-fail pre-HTTP
        //     // THE AUTHORISE SEAM: when true (the DEFAULT) the package reacts to the
        //     // order_approved webhook by calling POST /orders/{id}/authorise from a
        //     // QUEUED listener (a queue worker is required). Set false ONLY if you
        //     // enabled Tamara's merchant-side auto-authorisation or authorise manually —
        //     // an order left un-authorised wedges at 'approved' and EXPIRES after 72h.
        //     // Default-ON: TRUE unless you explicitly opt out. resolveAutoAuthorise()
        //     // honors env()'s "true"/"false"→bool coercion, maps a blank/absent value to
        //     // the default-ON seam, and reads "0"/"no"/"off" as a false opt-out (§8.1).
        //     // (A naive (bool)/string comparison mishandles either a blank OR an env-false.)
        //     'auto_authorise' => \Gulf\Payments\Gateways\Tamara\TamaraConfig::resolveAutoAuthorise(env('TAMARA_AUTO_AUTHORISE')),
        //     'timeout' => env('TAMARA_TIMEOUT', 30),
        //     // One-time zero-code defaults: Tamara's /checkout body requires consumer/
        //     // shipping/item data the package's FlowContext does not carry. Fill these
        //     // ONCE; override per-charge via ->withGatewayOptions().
        //     'defaults' => [
        //         'consumer_email' => env('TAMARA_DEFAULT_CONSUMER_EMAIL'),
        //         'phone_number' => env('TAMARA_DEFAULT_PHONE'),      // REQUIRED by Tamara; Customer has no phone
        //         'country_code' => null,                             // null => derived from currency (SAR→SA …)
        //         'first_name' => null, 'last_name' => null,          // fallbacks for name splitting
        //         'shipping_address' => [
        //             'line1' => '', 'line2' => '', 'city' => '', 'region' => '',
        //             'postal_code' => '', 'country_code' => null,    // null => the derived country
        //         ],
        //         'item_name' => 'Order', 'item_type' => 'Physical',
        //         'description' => 'Order payment',
        //         'locale' => 'en_US',                                // or ar_SA
        //         'shipping_company' => null,                         // capture shipping_info
        //         'refund_comment' => null,                           // default refund comment
        //         'notification_url' => null,                         // null => {app}/{webhooks.prefix}/tamara
        //     ],
        // ],

        // Tap Payments (KNET / mada / GCC cards / Benefit / Apple Pay) — the package's 6th
        // driver (hosted checkout + real auth-then-capture + card-3DS + refunds + native
        // idempotency + webhook/return confirmation). Uses the `hosted_checkout` flow (and
        // `authorize_capture` for auth-then-capture; point a flow block's 'gateway' at 'tap').
        // Shipped COMMENTED like the tabby/tamara stubs; activated by
        // `payments:install --gateway=tap`. Environment IS the KEY PREFIX (sk_test_ / sk_live_)
        // — a SINGLE host either way (https://api.tap.company; Tap has no separate sandbox host).
        // The SAME secret key both authenticates (Bearer) and signs the webhook `hashstring` —
        // there is NO separate webhook secret.
        // 'tap' => [
        //     'driver' => \Gulf\Payments\Gateways\Tap\TapGateway::class,
        //     'secret_key' => env('TAP_SECRET_KEY'),         // sk_test_ / sk_live_ — Bearer + hashstring signing
        //     'base_url' => env('TAP_BASE_URL', 'https://api.tap.company'), // single host (override only for a proxy/mock)
        //     'merchant_id' => env('TAP_MERCHANT_ID'),       // OPTIONAL — marketplace/sub-merchant only
        //     'lang_code' => env('TAP_LANG_CODE', 'en'),     // hosted-page language (en|ar)
        //     // Currency allow-list — CONFIG DATA, not code (KNET<->KWD, mada<->SAR locks are
        //     // gated here + the src_all default; confirm your Tap account's enabled currencies).
        //     'currencies' => ['KWD', 'SAR', 'AED', 'BHD', 'OMR', 'QAR', 'EGP', 'USD'],
        //     'timeout' => env('TAP_TIMEOUT', 30),
        //     // One-time zero-code defaults: the /v2/charges body needs a customer phone +
        //     // source the package's FlowContext does not carry. Fill these ONCE; override
        //     // per-charge via ->withGatewayOptions([...]).
        //     'defaults' => [
        //         'customer_email' => env('TAP_DEFAULT_CUSTOMER_EMAIL'), // syntactically valid fallback email
        //         'customer_phone' => ['country_code' => 965, 'number' => 50000000], // fallback phone
        //         'source_id' => 'src_all',        // src_all (all methods) | src_card | src_kw.knet | src_sa.mada | ...
        //         'three_d_secure' => true,        // card 3DS on the hosted page
        //         'description' => 'Order payment',
        //         'lang' => 'en',
        //         'post_url' => null,              // null => url({webhooks.prefix}/tap)
        //         // Authorize-flow hold fallback (auto-VOID/CAPTURE if never acted on):
        //         'auto' => ['type' => 'VOID', 'time' => 168], // hours, 1–168
        //     ],
        // ],

        // PayTabs (mada / cards / KNET / GCC+MENA — KSA / UAE / Egypt / Oman / Jordan /
        // Global) — the package's 7th driver (hosted checkout + real auth→capture(partial)→
        // void + refunds + card-3DS + webhook/return confirmation). Uses the
        // `hosted_checkout` flow AND the `authorize_capture` flow (point a flow block's
        // 'gateway' at 'paytabs'). Shipped COMMENTED like the tabby/tamara/tap stubs;
        // activated by `payments:install --gateway=paytabs`. Test-vs-live is the PROFILE (a
        // test profile_id + its Server Key) on the SAME host — no sandbox subdomain, no
        // test_mode flag. The REGION host is REQUIRED (no default): the profile_id +
        // server_key are scoped to it, and a mismatch surfaces as PayTabs'
        // "(E): Authentication failed". Auth is the RAW server key in the `authorization`
        // header (NOT Bearer) + profile_id in every body. The SAME Server Key signs BOTH
        // verification channels (raw-body `Signature` header on the IPN; sorted-querystring
        // `signature` field on the return) — there is NO separate webhook secret.
        // 'paytabs' => [
        //     'driver' => \Gulf\Payments\Gateways\PayTabs\PayTabsGateway::class,
        //     'profile_id' => env('PAYTABS_PROFILE_ID'),   // body field on every call (region-scoped)
        //     'server_key' => env('PAYTABS_SERVER_KEY'),   // raw `authorization` header + BOTH HMAC schemes
        //     'client_key' => env('PAYTABS_CLIENT_KEY'),   // OPTIONAL — client-side SDKs only; never used by this driver
        //     // REQUIRED — your region host (NO default): https://secure.paytabs.sa (KSA) |
        //     // https://secure.paytabs.com (UAE) | https://secure-egypt.paytabs.com (Egypt) |
        //     // https://secure-global.paytabs.com (Global).
        //     'base_url' => env('PAYTABS_BASE_URL'),
        //     // Currency allow-list — CONFIG DATA, not code (must match your profile's region;
        //     // mada↔SAR / KNET↔KWD locks are acquirer-enforced and gated here).
        //     'currencies' => ['SAR', 'AED', 'EGP', 'USD'],
        //     'timeout' => env('PAYTABS_TIMEOUT', 30),
        //     // One-time zero-code defaults (all optional — PayTabs' customer_details is optional):
        //     'defaults' => [
        //         'customer_email' => env('PAYTABS_DEFAULT_CUSTOMER_EMAIL'), // fallback when the charge has no customer email
        //         'customer_street' => null,               // optional street1 for customer_details (omitted when unset)
        //         'cart_description' => 'Order payment',   // required by PayTabs, 1–128 chars
        //         'paypage_lang' => 'en',                  // hosted-page language (en|ar)
        //         'callback_url' => null,                  // null => url({webhooks.prefix}/paytabs); MUST be HTTPS in production
        //         'hide_shipping' => true,
        //         'tran_class' => 'ecom',                  // ecom | recurring | moto
        //     ],
        // ],

        // Amazon Payment Services (APS, ex-PayFort — cards / mada / MEEZA / Apple Pay / KNET /
        // STC Pay; Egypt / UAE / KSA / Jordan / GCC) — the package's 8th driver (form-POST
        // hosted checkout + real auth→capture(partial)→void(FULL-only)→refund(partial) + card
        // 3DS + signed return AND webhook confirmation). Lights the `hosted_checkout` AND
        // `authorize_capture` flows config-only. Shipped COMMENTED like the tabby/tamara/tap/
        // paytabs stubs; uncomment + set the env to enable.
        // THE WRINKLE: APS initiation is a signed FORM-POST, not a GET URL — the next-action is
        // RedirectAction{method:'POST', parameters, type: RedirectPost}; render it with the
        // shipped `payments::post-redirect` view (redirectUrl() alone is NOT enough — see
        // docs/gateways/aps.md). TWO SECRETS: the SHA REQUEST phrase signs everything we SEND;
        // the SHA RESPONSE phrase verifies everything APS sends BACK (return + webhook). Never
        // cross them (a crossed pair surfaces as message code 008). Amounts are MINOR-UNIT
        // integers. Test-vs-live is the HOST PAIR, derived from test_mode (sbcheckout/
        // sbpaymentservices vs checkout/paymentservices .payfort.com) + your test credentials.
        // 'aps' => [
        //     'driver' => \Gulf\Payments\Gateways\Aps\ApsGateway::class,
        //     'access_code' => env('APS_ACCESS_CODE'),                 // per-channel API access token (a body field)
        //     'merchant_identifier' => env('APS_MERCHANT_IDENTIFIER'), // merchant account id (a body field)
        //     'sha_request_phrase' => env('APS_SHA_REQUEST_PHRASE'),   // signs OUTBOUND (redirect fields + API bodies)
        //     'sha_response_phrase' => env('APS_SHA_RESPONSE_PHRASE'), // verifies INBOUND (return + notification)
        //     'sha_type' => env('APS_SHA_TYPE', 'sha256'),             // sha256 (default) | sha512 — MUST match Security Settings
        //     'test_mode' => env('APS_TEST_MODE', true),               // selects the sb… vs prod host pair
        //     'checkout_base_url' => null,                             // optional override; else derived from test_mode
        //     'api_base_url' => null,                                  // optional override; else derived from test_mode
        //     'language' => 'en',                                      // en | ar — part of the signed set
        //     // Currency allow-list — CONFIG DATA, not code (must match your APS account's enabled set).
        //     'currencies' => ['AED', 'SAR', 'EGP', 'USD'],
        //     'timeout' => env('APS_TIMEOUT', 30),
        //     // One-time zero-code defaults:
        //     'defaults' => [
        //         'customer_email' => env('APS_DEFAULT_CUSTOMER_EMAIL'), // REQUIRED fallback when the charge has no customer email
        //         'order_description' => 'Order payment',
        //         'return_url' => null,   // null => webhook-only; else your POST-capable return endpoint (the stub)
        //         'payment_option' => null, // e.g. 'MADA' to lock the scheme; null lets APS offer all
        //     ],
        // ],

        // Fawry / FawryPay (Egypt — hosted card page + mobile wallets + the PayAtFawry
        // reference-code cash model) — the package's 9th driver. Uses the `hosted_checkout`
        // flow (and `authorize_capture` for card auth-holds). A PayAtFawry checkout returns
        // NO redirect: the row sits at `processing` (for DAYS, legitimately) and the customer
        // pays cash against $pending->result()->raw->get('referenceNumber') at any Fawry
        // outlet; the Notification V2 webhook flips it to PAID. THE SIGNATURE IS THE AUTH:
        // no bearer token — every request carries a plain secret-suffixed SHA-256 signature
        // (NOT HMAC), and the webhook messageSignature is verified the same way. Amounts are
        // MAJOR-unit 2dp EGP strings. Shipped COMMENTED like the tabby/tamara/tap/paytabs/aps
        // stubs; uncomment + set the env to enable.
        // 'fawry' => [
        //     'driver' => \Gulf\Payments\Gateways\Fawry\FawryGateway::class,
        //     'merchant_code' => env('FAWRY_MERCHANT_CODE'),
        //     'secure_key' => env('FAWRY_SECURE_KEY'),        // the merchant secure hash key — signs EVERYTHING
        //     // STAGING by default (money-safe): production requires the explicit prod host
        //     // (https://www.atfawry.com — confirm against your onboarding pack).
        //     'base_url' => env('FAWRY_BASE_URL', 'https://atfawry.fawrystaging.com'),
        //     'currencies' => ['EGP'],                        // Fawry is Egypt-domestic
        //     'timeout' => env('FAWRY_TIMEOUT', 30),
        //     'defaults' => [
        //         'payment_method' => 'PayAtFawry',           // PayAtFawry | CARD | MWALLET | VALU
        //         'customer_mobile' => env('FAWRY_DEFAULT_CUSTOMER_MOBILE'), // 01xxxxxxxxx — Fawry SMSes the reference
        //         'customer_email' => env('FAWRY_DEFAULT_CUSTOMER_EMAIL'),
        //         'customer_name' => 'Customer',
        //         'language' => 'en-gb',                      // en-gb | ar-eg
        //         'description' => 'Order payment',
        //         'payment_expiry_hours' => null,             // null => Fawry account default (reference TTL)
        //         'checkout_init_path' => '/fawrypay-api/api/payments/init', // hosted CARD page entry (verify in sandbox)
        //         'order_webhook_url' => null,                // null => url({webhooks.prefix}/fawry)
        //     ],
        // ],

        // PayPal (global) — the package's 10th and FINAL driver: hosted approve-redirect on
        // Orders v2 (create → approve link → return/webhook → capture), real auth-then-capture,
        // refunds, native PayPal-Request-Id idempotency, and the package's FIRST asymmetric
        // (RSA/certificate) webhook verify + FIRST OAuth token credential. Uses the
        // `hosted_checkout` flow (and `authorize_capture`). An approved PayPal order is NEVER
        // captured by PayPal on its own — the package reacts to the order-approved confirmation
        // by capturing (or authorizing, per the order intent) from a QUEUED reactor, so a queue
        // worker is required. Environment IS the host: sandbox api-m.sandbox.paypal.com (the
        // default) vs production api-m.paypal.com — set PAYPAL_BASE_URL consciously for live.
        // Shipped COMMENTED like the tabby/tamara/tap/paytabs/aps/fawry blocks; uncomment + set
        // the env to enable.
        // 'paypal' => [
        //     'driver' => \Gulf\Payments\Gateways\PayPal\PayPalGateway::class,
        //     'client_id' => env('PAYPAL_CLIENT_ID'),          // OAuth2 client_credentials pair —
        //     'client_secret' => env('PAYPAL_CLIENT_SECRET'),  // exchanged for a cached ~9h Bearer token
        //     // The webhook SUBSCRIPTION id (Developer Dashboard → Webhooks). The verify anchor for
        //     // BOTH verification paths — the webhook ingress fails CLOSED without it.
        //     'webhook_id' => env('PAYPAL_WEBHOOK_ID'),
        //     'base_url' => env('PAYPAL_BASE_URL', 'https://api-m.sandbox.paypal.com'),
        //     'currencies' => ['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'JPY'], // config DATA, fast-fail pre-HTTP
        //     // THE APPROVE→CAPTURE SEAM: when true (the default) the package reacts to the
        //     // order-approved confirmation by calling POST /orders/{id}/capture (or /authorize,
        //     // per the order intent) from the queued reactor. Set false ONLY if you capture
        //     // manually — an approved order is NEVER captured by PayPal on its own.
        //     'auto_authorise' => env('PAYPAL_AUTO_AUTHORISE', true),
        //     'timeout' => env('PAYPAL_TIMEOUT', 30),
        //     'defaults' => [
        //         'brand_name' => env('PAYPAL_BRAND_NAME'),    // shown on the PayPal approval page
        //         'locale' => 'en-US',
        //         'user_action' => 'PAY_NOW',                  // approval-page button verb
        //         'shipping_preference' => 'NO_SHIPPING',      // digital-goods default; override for physical
        //         'description' => 'Order payment',
        //         'note_to_payer' => null,                     // default refund note
        //     ],
        // ],

    ],

    /*
    |--------------------------------------------------------------------------
    | Flows
    |--------------------------------------------------------------------------
    |
    | A flow binds a named orchestration STRATEGY to a gateway plus data-only
    | 'params'. Correctness lives in the strategy class, never in this array.
    | Three flows ship as sensible defaults; apps may rename or duplicate them.
    |
    | 'sca' (payment_intent / save_card): the 3D-Secure request policy. 'any'
    | requests 3DS on every charge (Stripe request_three_d_secure => 'any');
    | 'required' (or omitted) leaves Stripe's automatic engine to decide. A
    | config-only 3DS control — no custom gateway needed.
    |
    | 'gateway_options' (any flow): a RESERVED per-flow passthrough array of
    | gateway-specific request fields (e.g. receipt_email, statement_descriptor,
    | statement_descriptor_suffix, description, payment_method_types; on pay_link:
    | customer_email, allow_promotion_codes). Its keys are merged verbatim into
    | the gateway payload with NO translation — bounded and documented-unportable
    | by design. The facade equivalent is ->withGatewayOptions([...]), which wins
    | over these config values on a key conflict. See docs for per-flow examples.
    |
    */

    'flows' => [

        // "Pay now." Create a PaymentIntent and confirm.
        'pay_now' => [
            'gateway' => 'stripe',
            'strategy' => 'payment_intent',
            'params' => [
                'capture' => 'automatic',
                'confirmation' => 'automatic',
                'sca' => 'required',
            ],
        ],

        // "Book for free now (a hold), pay within 24h or auto-void."
        'book_pay_later' => [
            'gateway' => 'stripe',
            'strategy' => 'authorize_capture',
            'params' => [
                'capture' => 'manual',
                'hold_for' => '24h',
                'on_expiry' => 'void',
            ],
        ],

        // "Deposit now, charge the remaining balance after an action or time."
        'deposit_balance' => [
            'gateway' => 'stripe',
            'strategy' => 'deposit_balance',
            'params' => [
                'deposit' => 'immediate',
                'balance' => 'deferred',
                'settle' => 'action',
                'off_session' => true,
            ],
        ],

        // "Redirect to a hosted checkout / pay-by-link page." (Stripe Checkout.)
        'pay_link' => [
            'gateway' => 'stripe',
            'strategy' => 'hosted_checkout',
            'params' => [
                'mode' => 'payment',
                'success_url' => '/pay/success',
                'cancel_url' => '/pay/cancel',
            ],
        ],

        // "Recurring / subscription billing." First charge saves the card
        // off-session; renewals are charged by the SettleDueSubscriptions sweep.
        'subscription' => [
            'gateway' => 'stripe',
            'strategy' => 'recurring',
            'params' => [
                'off_session' => true,
            ],
        ],

        // "Save a card for later." (v2.0.0 Wave 2.) Tokenize a payment method
        // against a customer with NO money movement, via a Stripe SetupIntent.
        // The row is amount 0, keyed on the seti_. Reached via
        // Payments::customers()->saveCard($ownerOrCus, [...]).
        'save_card' => [
            'gateway' => 'stripe',
            'strategy' => 'save_card',
            'params' => [
                'usage' => 'off_session',
                'confirmation' => 'automatic',
                'sca' => 'required',
            ],
        ],

    ],

];
