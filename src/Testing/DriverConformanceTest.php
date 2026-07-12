<?php

declare(strict_types=1);

namespace Gulf\Payments\Testing;

use Gulf\Payments\Contracts\GatewayDriver;
use Gulf\Payments\Contracts\SupportsConnectedAccounts;
use Gulf\Payments\Contracts\SupportsConnectedAccountScoping;
use Gulf\Payments\Contracts\SupportsPayouts;
use Gulf\Payments\Contracts\SupportsRefundManagement;
use Gulf\Payments\Contracts\SupportsReturnConfirmation;
use Gulf\Payments\Contracts\SupportsSetupIntents;
use Gulf\Payments\Contracts\SupportsTransfers;
use Gulf\Payments\Data\FlowContext;
use Gulf\Payments\Data\GatewayResponse;
use Gulf\Payments\Data\RefundRequest;
use Gulf\Payments\Enums\Capability;
use Gulf\Payments\Enums\PaymentStatus;
use Gulf\Payments\Enums\RefundStatus;
use Gulf\Payments\Exceptions\UnmappedGatewayStatus;
use Gulf\Payments\Exceptions\UnsupportedCapability;
use Gulf\Payments\PaymentsServiceProvider;
use Orchestra\Testbench\TestCase;

/**
 * The published, driver-conformance Pest/PHPUnit kit (Wave 4 item A).
 *
 * Turns "add a gateway" from bespoke QA into an inherited CI checklist. A
 * concrete gateway package (built-in or third-party) extends this class,
 * implements the abstract hooks below, and inherits every assertion for
 * free — including the CRITICAL reference round-trip check that would have
 * caught the Wave-3 hosted-checkout `cs_...` keying bug (WAVE3_AUDIT.txt
 * follow-up #1): a row keyed on whatever initiate()/wrap produced MUST be
 * matchable by parseWebhook() for every webhook fixture, or the row is
 * permanently unreachable by webhooks despite money having moved.
 *
 * This base class extends Orchestra\Testbench\TestCase rather than plain
 * PHPUnit\Framework\TestCase: conformance assertions are pure driver-level
 * primitive/parseWebhook() calls (no database, no queue, no HTTP kernel), but
 * the package's OWN exception factories (UnsupportedCapability::for(),
 * UnmappedGatewayStatus::for()) resolve translated messages via the
 * Laravel `trans()` helper, which needs a booted container. A concrete test
 * still only needs to build a network-free GatewayDriver instance (a
 * stubbed SDK client, a fake, ...) — nothing here talks to a database or the
 * network.
 *
 * Every hook is deliberately permissive: a driver that discloses no
 * unsupported capability (Stripe, FakeGatewayDriver — both "fullest
 * featured" drivers) simply returns an empty disclaimedCapabilities() list,
 * and the "disclaimed capability must throw" half of the honesty assertion
 * runs zero iterations rather than being forced to fabricate a fake gap.
 */
abstract class DriverConformanceTest extends TestCase
{
    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            PaymentsServiceProvider::class,
        ];
    }

    /**
     * Build a fresh, network-free GatewayDriver instance. Called once per
     * assertion (and once per fixture inside the round-trip test) so no
     * state leaks between checks.
     */
    abstract protected function makeDriver(): GatewayDriver;

    /**
     * Capability => zero-argument closure invoking the ONE driver primitive
     * that capability gates, against a driver built via makeDriver() (each
     * closure receives the driver instance). The closure must be entirely
     * network-free (stub the SDK/HTTP client backing makeDriver()) and must
     * not itself throw for a capability the driver claims to support.
     *
     * Only include capabilities your driver can probe this way without a live
     * network call — capabilities with no direct 1:1 primitive (e.g.
     * ThreeDSecure, OffSession, NativeIdempotency, Webhooks, NativeEventDedup,
     * PartialCapture, PartialRefund) are legitimately omitted; supports()
     * honesty for those is out of this kit's scope.
     *
     * @return array<string, \Closure(GatewayDriver): mixed>
     */
    abstract protected function capabilityProbes(): array;

    /**
     * Capability::name values (a subset of capabilityProbes()' keys) the
     * driver is expected to DISCLAIM — supports() must return false and
     * invoking the mapped probe must throw UnsupportedCapability. Return []
     * when the driver supports everything it is probed for (Stripe and
     * FakeGatewayDriver both do today).
     *
     * @return list<string>
     */
    abstract protected function disclaimedCapabilities(): array;

    /**
     * Fixtures proving status-mapping TOTALITY: every entry's native value
     * must resolve, via mapNativeStatus(), to the paired PaymentStatus.
     *
     * @return list<array{native: mixed, expected: PaymentStatus}>
     */
    abstract protected function statusFixtures(): array;

    /**
     * Resolve one native status representation (whatever shape your driver's
     * status fixtures use) to a PaymentStatus, throwing UnmappedGatewayStatus
     * for anything unrecognized. Concrete classes typically delegate to their
     * driver's own status-mapper class.
     */
    abstract protected function mapNativeStatus(mixed $native): PaymentStatus;

    /**
     * A native status value GUARANTEED unrecognized by mapNativeStatus(), used
     * to prove the unknown-status path throws rather than silently defaulting.
     */
    abstract protected function unknownNativeStatus(): mixed;

    /**
     * Fixtures proving parseWebhook() DETERMINISM: parsing the identical raw
     * bytes twice must yield the identical NormalizedEvent::$eventId both
     * times (the dedupe-unique-index contract).
     *
     * @return list<array{payload: string, headers: array<string, mixed>}>
     */
    abstract protected function determinismFixtures(): array;

    /**
     * The CRITICAL round-trip fixtures (WAVE3_AUDIT.txt follow-up #1). Each
     * entry names the primitive that "initiates" a row (createIntent /
     * createCheckoutSession / authorize), the FlowContext to call it with, and
     * a callable that — given the reference the initiator ACTUALLY produced —
     * builds the raw webhook payload bytes. The kit then asserts
     * parseWebhook() of that payload resolves to the SAME reference.
     *
     * Building the payload from the initiator's own returned reference (not a
     * hand-typed literal) is what makes this a genuine round-trip check
     * rather than two independently-plausible-looking constants.
     *
     * $headers may be a plain array (when it does not depend on the payload
     * bytes) OR a closure(string $payload): array — needed by gateways whose
     * signature header is computed FROM the final payload bytes (Stripe's
     * HMAC), which are only known once $payload has resolved the stored
     * reference into concrete JSON.
     *
     * @return list<array{
     *     initiator: 'createIntent'|'createCheckoutSession'|'authorize',
     *     context: FlowContext,
     *     payload: \Closure(string $storedReference): string,
     *     headers?: array<string, mixed>|\Closure(string $payload): array<string, mixed>,
     * }>
     */
    abstract protected function webhookFixtures(): array;

    /**
     * Assertion 1 — supports() honesty: a claimed capability's probe must not
     * throw UnsupportedCapability; a disclaimed capability's probe must.
     */
    final public function test_supports_honesty(): void
    {
        $probes = $this->capabilityProbes();
        $disclaimed = $this->disclaimedCapabilities();

        if ($probes === []) {
            self::markTestSkipped('No capabilityProbes() registered for this driver.');
        }

        foreach ($probes as $capabilityName => $probe) {
            $driver = $this->makeDriver();
            $capability = $this->capabilityByName($capabilityName);
            $supported = $driver->supports($capability);

            if (in_array($capabilityName, $disclaimed, true)) {
                self::assertFalse(
                    $supported,
                    "Driver::supports(Capability::{$capabilityName}) must be false — it is listed in disclaimedCapabilities().",
                );

                try {
                    $probe($driver);
                    self::fail("Invoking the {$capabilityName} primitive on a driver that disclaims it must throw UnsupportedCapability.");
                } catch (UnsupportedCapability) {
                    $this->addToAssertionCount(1);
                }

                continue;
            }

            self::assertTrue(
                $supported,
                "Driver::supports(Capability::{$capabilityName}) must be true — it is probed as a CLAIMED capability.",
            );

            try {
                $probe($driver);
            } catch (UnsupportedCapability $e) {
                self::fail("Driver claims to support {$capabilityName} (supports() === true) but its primitive threw UnsupportedCapability: {$e->getMessage()}");
            }
        }
    }

    /**
     * Assertion 2 — status-mapping totality: every fixture maps to its
     * expected PaymentStatus.
     */
    final public function test_status_mapping_totality(): void
    {
        $fixtures = $this->statusFixtures();
        self::assertNotSame([], $fixtures, 'statusFixtures() must not be empty.');

        foreach ($fixtures as $i => $fixture) {
            $mapped = $this->mapNativeStatus($fixture['native']);

            self::assertSame(
                $fixture['expected'],
                $mapped,
                "statusFixtures()[{$i}] did not map to the expected PaymentStatus.",
            );
        }
    }

    /**
     * Assertion 2b — an unrecognized native status throws UnmappedGatewayStatus
     * rather than silently defaulting to a guessed PaymentStatus.
     */
    final public function test_unknown_status_throws_unmapped_gateway_status(): void
    {
        try {
            $this->mapNativeStatus($this->unknownNativeStatus());
            self::fail('mapNativeStatus() must throw UnmappedGatewayStatus for unknownNativeStatus().');
        } catch (UnmappedGatewayStatus) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * Assertion 3 — parseWebhook() determinism: parsing the SAME raw bytes
     * twice yields the IDENTICAL eventId both times.
     */
    final public function test_parse_webhook_is_deterministic(): void
    {
        $fixtures = $this->determinismFixtures();
        self::assertNotSame([], $fixtures, 'determinismFixtures() must not be empty.');

        foreach ($fixtures as $i => $fixture) {
            $driver = $this->makeDriver();
            $first = $driver->parseWebhook($fixture['payload'], $fixture['headers']);
            $second = $driver->parseWebhook($fixture['payload'], $fixture['headers']);

            self::assertNotNull($first, "determinismFixtures()[{$i}]: first parseWebhook() call returned null.");
            self::assertNotNull($second, "determinismFixtures()[{$i}]: second parseWebhook() call returned null.");
            self::assertSame(
                $first->eventId,
                $second->eventId,
                "determinismFixtures()[{$i}]: parsing identical bytes twice produced different eventId values — the dedupe unique index would not collapse a redelivery.",
            );
        }
    }

    /**
     * Assertion 4 — RedirectAction well-formedness: whenever a webhook fixture
     * (or a probe) surfaces a RedirectAction, it must carry a non-empty url OR
     * a non-empty clientSecret (never neither — a next-action a consumer
     * cannot act on), and $method must be a real HTTP verb.
     */
    final public function test_redirect_actions_are_well_formed(): void
    {
        $fixtures = $this->webhookFixtures();
        self::assertNotSame([], $fixtures, 'webhookFixtures() must not be empty.');

        foreach ($fixtures as $i => $fixture) {
            $driver = $this->makeDriver();
            $response = $driver->{$fixture['initiator']}($fixture['context']);
            $action = $response->action();

            if ($action === null) {
                // No next-action for this fixture (e.g. a plain confirmed
                // charge) — nothing to check, but still count as tested so a
                // driver whose fixtures never surface a RedirectAction
                // doesn't leave this test "risky" (no assertions performed).
                $this->addToAssertionCount(1);

                continue;
            }

            self::assertTrue(
                $action->url !== '' || ($action->clientSecret !== null && $action->clientSecret !== ''),
                "webhookFixtures()[{$i}]: RedirectAction has neither a url nor a clientSecret — a consumer cannot act on it.",
            );
            self::assertContains(
                strtoupper($action->method),
                ['GET', 'POST'],
                "webhookFixtures()[{$i}]: RedirectAction::\$method must be GET or POST.",
            );
        }
    }

    /**
     * Assertion 5 — CRITICAL reference round-trip (WAVE3_AUDIT.txt follow-up
     * #1): for every webhook fixture, the reference initiate()/wrap ACTUALLY
     * produced must be matchable by parseWebhook() of the corresponding raw
     * event bytes. This is the exact invariant that a hosted-checkout row
     * keyed on `cs_...` (no payment_intent yet) but a webhook parser that only
     * ever resolves to `pi_...` would violate — the row becomes permanently
     * unreachable by every subsequent webhook despite money moving.
     *
     * v2.2.0 (Paymob): "matchable" is ALTERNATES-AWARE — the stored reference
     * may equal the event's canonical $gatewayReference OR any of its
     * $alternateReferences (the exact set WebhookController::ingest() tries
     * before giving up). For a driver that emits [] alternates (Stripe, Fake —
     * every existing driver) this DEGENERATES to the original strict
     * canonical-reference equality, so their conformance is unchanged; a driver
     * that re-keys across axes (Paymob: order-id row, txn-id canonical) is
     * matched via its order-id alternate exactly as the controller would.
     */
    final public function test_reference_round_trip_is_matchable_by_parse_webhook(): void
    {
        $fixtures = $this->webhookFixtures();
        self::assertNotSame([], $fixtures, 'webhookFixtures() must not be empty.');

        foreach ($fixtures as $i => $fixture) {
            $driver = $this->makeDriver();
            $response = $driver->{$fixture['initiator']}($fixture['context']);
            $storedReference = $response->gatewayReference();

            self::assertNotNull(
                $storedReference,
                "webhookFixtures()[{$i}]: {$fixture['initiator']}() produced no gatewayReference to round-trip against.",
            );

            $payload = ($fixture['payload'])($storedReference);
            $headers = $fixture['headers'] ?? [];
            $headers = $headers instanceof \Closure ? $headers($payload) : $headers;
            $event = $driver->parseWebhook($payload, $headers);

            self::assertNotNull(
                $event,
                "webhookFixtures()[{$i}]: parseWebhook() returned null for a payload built from the driver's OWN stored reference ({$storedReference}) — this row would be permanently unmatched by every webhook.",
            );

            // The exact match set the ingress uses: canonical reference first,
            // then every alternate reference (empty for existing drivers, so this
            // is strict canonical equality for them).
            $matchable = array_merge([$event->gatewayReference], $event->alternateReferences);

            self::assertContains(
                $storedReference,
                $matchable,
                "webhookFixtures()[{$i}]: the reference {$fixture['initiator']}()/wrap produced ({$storedReference}) is matched by NEITHER parseWebhook()'s canonical gatewayReference ({$event->gatewayReference}) NOR any of its alternateReferences [".implode(', ', $event->alternateReferences).'] — the exact class of bug that leaves a row unreachable by webhooks (WAVE3_AUDIT.txt follow-up #1).',
            );
        }
    }

    /**
     * v2.2.0 (Paymob) — OPTIONAL return-confirmation collapse fixtures. A driver
     * that implements Contracts\SupportsReturnConfirmation overrides this to prove
     * the ONE-DEDUPE-SLOT guarantee for a gateway with two confirmation channels
     * (a browser GET return AND a server POST webhook for the SAME payment): both
     * channels, parsed from the SAME stored reference, must (a) round-trip that
     * reference the alternates-aware way parseWebhook() does, and (b) synthesize
     * the IDENTICAL $eventId so they claim the SAME (gateway, event_id) dedupe
     * slot — whichever lands first wins, the other is a clean duplicate no-op.
     * Default [] (the assertion below skips) so a driver WITHOUT the side-interface
     * — or one that does not opt in — is unaffected. Each fixture names the
     * initiator + FlowContext (as webhookFixtures()), then a webhook side (raw
     * payload bytes) and a return side (query params), each built FROM the
     * reference the initiator ACTUALLY produced.
     *
     * @return list<array{
     *     initiator: 'createIntent'|'createCheckoutSession'|'authorize',
     *     context: FlowContext,
     *     webhook: array{
     *         payload: \Closure(string $storedReference): string,
     *         headers?: array<string, mixed>|\Closure(string $payload): array<string, mixed>,
     *     },
     *     return: array{
     *         query: \Closure(string $storedReference): array<string, mixed>,
     *         headers?: array<string, mixed>|\Closure(array<string, mixed> $query): array<string, mixed>,
     *     },
     * }>
     */
    protected function returnFixtures(): array
    {
        return [];
    }

    /**
     * Assertion 5b (v2.2.0, Paymob) — the RETURN+WEBHOOK COLLAPSE: for every
     * fixture, parseReturn() and parseWebhook() of the same logical transition
     * both match the stored reference (alternates-aware) AND produce the IDENTICAL
     * $eventId (so the browser return and its webhook redelivery occupy exactly ONE
     * dedupe slot — the payment is applied at most once). Guarded by instanceof
     * SupportsReturnConfirmation, consistent with the Wave-1/2/3 optional-surface
     * skips. Skipped for a driver that registers no fixtures (Stripe, Fake, and
     * every webhook-only driver).
     */
    final public function test_return_and_webhook_collapse_to_one_dedupe_slot(): void
    {
        $fixtures = $this->returnFixtures();

        if ($fixtures === []) {
            self::markTestSkipped('No returnFixtures() registered for this driver.');
        }

        foreach ($fixtures as $i => $fixture) {
            $driver = $this->makeDriver();

            self::assertInstanceOf(
                SupportsReturnConfirmation::class,
                $driver,
                "returnFixtures()[{$i}] is registered but the driver does not implement SupportsReturnConfirmation.",
            );

            $response = $driver->{$fixture['initiator']}($fixture['context']);
            $storedReference = $response->gatewayReference();

            self::assertNotNull(
                $storedReference,
                "returnFixtures()[{$i}]: {$fixture['initiator']}() produced no gatewayReference to round-trip against.",
            );

            // The server-to-server webhook side.
            $payload = ($fixture['webhook']['payload'])($storedReference);
            $webhookHeaders = $fixture['webhook']['headers'] ?? [];
            $webhookHeaders = $webhookHeaders instanceof \Closure ? $webhookHeaders($payload) : $webhookHeaders;
            $webhookEvent = $driver->parseWebhook($payload, $webhookHeaders);

            // The browser return side.
            $query = ($fixture['return']['query'])($storedReference);
            $returnHeaders = $fixture['return']['headers'] ?? [];
            $returnHeaders = $returnHeaders instanceof \Closure ? $returnHeaders($query) : $returnHeaders;
            $returnEvent = $driver->parseReturn($query, $returnHeaders);

            self::assertNotNull(
                $webhookEvent,
                "returnFixtures()[{$i}]: parseWebhook() returned null for a payload built from the driver's OWN stored reference ({$storedReference}).",
            );
            self::assertNotNull(
                $returnEvent,
                "returnFixtures()[{$i}]: parseReturn() returned null for a query built from the driver's OWN stored reference ({$storedReference}).",
            );

            // (a) parseReturn round-trips the stored reference the SAME way
            // parseWebhook() does — canonical OR any alternate (the exact match
            // set WebhookController::ingest() tries).
            $matchable = array_merge([$returnEvent->gatewayReference], $returnEvent->alternateReferences);

            self::assertContains(
                $storedReference,
                $matchable,
                "returnFixtures()[{$i}]: the stored reference ({$storedReference}) is matched by NEITHER parseReturn()'s canonical gatewayReference ({$returnEvent->gatewayReference}) NOR any of its alternateReferences — the browser return would leave the row unmatched.",
            );

            // (b) THE COLLAPSE: a return and its webhook for the SAME logical
            // transition MUST synthesize the IDENTICAL eventId so they claim the
            // SAME (gateway, event_id) dedupe slot — whichever arrives first wins,
            // the other is a clean duplicate no-op (applied at most once).
            self::assertSame(
                $webhookEvent->eventId,
                $returnEvent->eventId,
                "returnFixtures()[{$i}]: parseReturn()'s eventId ({$returnEvent->eventId}) differs from parseWebhook()'s ({$webhookEvent->eventId}) for the SAME logical transition — the browser return and its webhook redelivery would occupy TWO dedupe slots and the payment could be applied twice.",
            );
        }
    }

    /**
     * v2.0.0 Wave 1 — OPTIONAL refund-surface round-trip fixtures. A driver that
     * implements Contracts\SupportsRefundManagement overrides this to prove
     * createRefund() returns a well-formed RefundDetail whose refund reference is
     * non-empty and whose gatewayReference/status match the expectation. Default
     * [] (the assertion below skips) so a driver WITHOUT the side-interface — or
     * one that simply does not opt into this check — is unaffected.
     *
     * @return list<array{
     *     request: RefundRequest,
     *     expectedStatus?: RefundStatus,
     *     expectedGatewayReference?: string,
     * }>
     */
    protected function refundRoundTripFixtures(): array
    {
        return [];
    }

    /**
     * Assertion 6 (Wave 1) — the refund surface round-trips: for every fixture,
     * createRefund() must yield a RefundDetail carrying a non-empty re_ reference
     * and (when asserted) the expected status / parent reference. Skipped for a
     * driver that registers no fixtures.
     */
    final public function test_refund_management_round_trip(): void
    {
        $fixtures = $this->refundRoundTripFixtures();

        if ($fixtures === []) {
            self::markTestSkipped('No refundRoundTripFixtures() registered for this driver.');
        }

        foreach ($fixtures as $i => $fixture) {
            $driver = $this->makeDriver();

            self::assertInstanceOf(
                SupportsRefundManagement::class,
                $driver,
                "refundRoundTripFixtures()[{$i}] is registered but the driver does not implement SupportsRefundManagement.",
            );

            $detail = $driver->createRefund($fixture['request']);

            self::assertNotSame(
                '',
                $detail->refundReference,
                "refundRoundTripFixtures()[{$i}]: createRefund() produced an empty refund reference.",
            );

            if (isset($fixture['expectedStatus'])) {
                self::assertSame(
                    $fixture['expectedStatus'],
                    $detail->status,
                    "refundRoundTripFixtures()[{$i}]: createRefund() status did not match the expected RefundStatus.",
                );
            }

            if (isset($fixture['expectedGatewayReference'])) {
                self::assertSame(
                    $fixture['expectedGatewayReference'],
                    $detail->gatewayReference,
                    "refundRoundTripFixtures()[{$i}]: RefundDetail::\$gatewayReference did not round-trip to the parent payment reference.",
                );
            }
        }
    }

    /**
     * v2.0.0 Wave 2 — OPTIONAL SetupIntent (save_card) round-trip fixtures. A
     * driver that implements Contracts\SupportsSetupIntents overrides this so the
     * createSetupIntent() -> parseWebhook() seti_ round-trip is proven: the seti_ a
     * createSetupIntent() ACTUALLY produced must be matchable by parseWebhook() of
     * the corresponding raw setup_intent.* event bytes (the same reference-round-
     * trip invariant as Assertion 5, but for the save_card mainline). Default []
     * (the assertion below skips) so a driver WITHOUT the side-interface is
     * unaffected. Same $payload/$headers shape as webhookFixtures().
     *
     * @return list<array{
     *     context: FlowContext,
     *     payload: \Closure(string $storedReference): string,
     *     headers?: array<string, mixed>|\Closure(string $payload): array<string, mixed>,
     * }>
     */
    protected function setupIntentRoundTripFixtures(): array
    {
        return [];
    }

    /**
     * Assertion 7 (Wave 2) — the seti_ REFERENCE ROUND-TRIP: for every fixture,
     * createSetupIntent()'s produced seti_ must be matchable by parseWebhook() of
     * the setup_intent.* event bytes (findByReference(seti_) advances the save_card
     * row). Guarded by instanceof SupportsSetupIntents so a subclass without the
     * side-interface skips. Skipped for a driver that registers no fixtures.
     */
    final public function test_setup_intent_reference_round_trip(): void
    {
        $fixtures = $this->setupIntentRoundTripFixtures();

        if ($fixtures === []) {
            self::markTestSkipped('No setupIntentRoundTripFixtures() registered for this driver.');
        }

        foreach ($fixtures as $i => $fixture) {
            $driver = $this->makeDriver();

            self::assertInstanceOf(
                SupportsSetupIntents::class,
                $driver,
                "setupIntentRoundTripFixtures()[{$i}] is registered but the driver does not implement SupportsSetupIntents.",
            );

            $response = $driver->createSetupIntent($fixture['context']);
            $storedReference = $response->gatewayReference();

            self::assertNotNull(
                $storedReference,
                "setupIntentRoundTripFixtures()[{$i}]: createSetupIntent() produced no seti_ reference to round-trip against.",
            );

            $payload = ($fixture['payload'])($storedReference);
            $headers = $fixture['headers'] ?? [];
            $headers = $headers instanceof \Closure ? $headers($payload) : $headers;
            $event = $driver->parseWebhook($payload, $headers);

            self::assertNotNull(
                $event,
                "setupIntentRoundTripFixtures()[{$i}]: parseWebhook() returned null for a setup_intent event built from the driver's OWN stored seti_ ({$storedReference}) — the save_card row would be permanently unmatched.",
            );
            self::assertSame(
                $storedReference,
                $event->gatewayReference,
                "setupIntentRoundTripFixtures()[{$i}]: parseWebhook()'s gatewayReference ({$event->gatewayReference}) does not match the seti_ createSetupIntent() produced ({$storedReference}).",
            );
        }
    }

    /**
     * v2.0.0 Wave 3 — OPTIONAL connect-webhook fixtures. A driver that implements
     * Contracts\SupportsConnectedAccounts overrides this to prove
     * parseConnectWebhook() lifts $connectedAccountId from the event's top-level
     * 'account' field (the ONLY producer of a non-null connectedAccountId, which
     * the connect ingress folds into the acct-prefixed dedupe key). Default []
     * (the assertion below skips) so a driver WITHOUT the side-interface is
     * unaffected. Same $payload/$headers shape as webhookFixtures(), plus the
     * expectedAccount the parse must extract.
     *
     * @return list<array{
     *     payload: string,
     *     headers?: array<string, mixed>|\Closure(string $payload): array<string, mixed>,
     *     expectedAccount: string,
     * }>
     */
    protected function connectWebhookFixtures(): array
    {
        return [];
    }

    /**
     * Assertion 8 (Wave 3) — the CONNECT connectedAccountId round-trip: for every
     * fixture, parseConnectWebhook() must return a NormalizedEvent whose
     * $connectedAccountId is the top-level 'account'. Guarded by instanceof
     * SupportsConnectedAccounts so a subclass without the side-interface skips —
     * consistent with the Wave-1/2 refund/setup-intent skips. Skipped for a driver
     * that registers no fixtures.
     */
    final public function test_parse_connect_webhook_extracts_connected_account(): void
    {
        $fixtures = $this->connectWebhookFixtures();

        if ($fixtures === []) {
            self::markTestSkipped('No connectWebhookFixtures() registered for this driver.');
        }

        foreach ($fixtures as $i => $fixture) {
            $driver = $this->makeDriver();

            self::assertInstanceOf(
                SupportsConnectedAccounts::class,
                $driver,
                "connectWebhookFixtures()[{$i}] is registered but the driver does not implement SupportsConnectedAccounts.",
            );

            $payload = $fixture['payload'];
            $headers = $fixture['headers'] ?? [];
            $headers = $headers instanceof \Closure ? $headers($payload) : $headers;

            $event = $driver->parseConnectWebhook($payload, $headers);

            self::assertNotNull(
                $event,
                "connectWebhookFixtures()[{$i}]: parseConnectWebhook() returned null for a connect event.",
            );
            self::assertSame(
                $fixture['expectedAccount'],
                $event->connectedAccountId,
                "connectWebhookFixtures()[{$i}]: parseConnectWebhook() did not lift connectedAccountId from the event's top-level 'account'.",
            );
        }
    }

    /**
     * v2.1 (MF-7) — OPTIONAL money-movement webhook round-trip fixtures. A driver
     * that implements Contracts\SupportsTransfers (or SupportsPayouts) overrides
     * this to prove the tr_/po_ a money-movement primitive ACTUALLY mints is
     * matchable by parseWebhook() of the corresponding raw event bytes — the same
     * reference-round-trip invariant as Assertion 5, extended to the Wave-5 money-
     * movement side branch. transfer / payout events are routed to TransferSync /
     * PayoutSync (never the transitioner), so a parser that stopped keying them on
     * their OWN id would silently 200-ignore every such webhook despite money
     * having moved. Default [] (the assertion below skips) so a driver WITHOUT the
     * side-interface — or one that does not opt in — is unaffected.
     *
     * Each fixture's `initiate` runs ONE money-movement primitive against the
     * driver and returns its GatewayResponse; `payload` builds the raw event bytes
     * FROM the reference that op actually produced (not a hand-typed literal — that
     * is what makes it a genuine round-trip). Same $headers shape as
     * webhookFixtures().
     *
     * @return list<array{
     *     initiate: \Closure(GatewayDriver): GatewayResponse,
     *     payload: \Closure(string $storedReference): string,
     *     headers?: array<string, mixed>|\Closure(string $payload): array<string, mixed>,
     * }>
     */
    protected function moneyMovementWebhookFixtures(): array
    {
        return [];
    }

    /**
     * Assertion 10 (v2.1, MF-7) — the money-movement REFERENCE ROUND-TRIP: for
     * every fixture, the tr_/po_ a money-movement primitive minted must be
     * matchable by parseWebhook() of the corresponding transfer.* / payout.* event
     * bytes. Guarded by instanceof SupportsTransfers|SupportsPayouts so a subclass
     * without either side-interface skips — consistent with the Wave-1/2/3
     * optional-surface skips. Skipped for a driver that registers no fixtures.
     */
    final public function test_money_movement_reference_round_trip(): void
    {
        $fixtures = $this->moneyMovementWebhookFixtures();

        if ($fixtures === []) {
            self::markTestSkipped('No moneyMovementWebhookFixtures() registered for this driver.');
        }

        foreach ($fixtures as $i => $fixture) {
            $driver = $this->makeDriver();

            self::assertTrue(
                $driver instanceof SupportsTransfers || $driver instanceof SupportsPayouts,
                "moneyMovementWebhookFixtures()[{$i}] is registered but the driver implements neither SupportsTransfers nor SupportsPayouts.",
            );

            $response = ($fixture['initiate'])($driver);
            $storedReference = $response->gatewayReference();

            self::assertNotNull(
                $storedReference,
                "moneyMovementWebhookFixtures()[{$i}]: the money-movement op produced no reference to round-trip against.",
            );

            $payload = ($fixture['payload'])($storedReference);
            $headers = $fixture['headers'] ?? [];
            $headers = $headers instanceof \Closure ? $headers($payload) : $headers;
            $event = $driver->parseWebhook($payload, $headers);

            self::assertNotNull(
                $event,
                "moneyMovementWebhookFixtures()[{$i}]: parseWebhook() returned null for an event built from the driver's OWN minted reference ({$storedReference}) — this money-movement row would be permanently unmatched by every webhook.",
            );
            self::assertSame(
                $storedReference,
                $event->gatewayReference,
                "moneyMovementWebhookFixtures()[{$i}]: parseWebhook()'s gatewayReference ({$event->gatewayReference}) does not match the reference the money-movement op minted ({$storedReference}).",
            );
        }
    }

    /**
     * v2.0.0 Wave 4.1 (Ruling A) — OPTIONAL one-shot scoping probe. A driver that
     * implements Contracts\SupportsConnectedAccountScoping overrides this to return
     * a closure that, given the driver, invokes ONE follow-up op (capture / void /
     * refund / retrieve) and returns the connected-account scope that op OBSERVED
     * (reading whatever the driver records). The kit calls it TWICE against the
     * same driver instance to prove one-shot semantics: the first op (after
     * forConnectedAccount() is armed) observes the scope; the second op — with no
     * fresh scope — observes null (the scope was cleared). Default null → the
     * assertion skips, so a driver WITHOUT the side-interface is unaffected.
     *
     * @return (\Closure(GatewayDriver): ?string)|null
     */
    protected function observeScopedOp(): ?\Closure
    {
        return null;
    }

    /**
     * Assertion 9 (Wave 4.1, Ruling A) — the connected-account scope is ONE-SHOT:
     * a scope armed via forConnectedAccount() is observed by the NEXT follow-up op
     * and then CLEARED, so a cached/singleton driver never strands a prior charge's
     * scope onto an unrelated op. Guarded by instanceof SupportsConnectedAccountScoping
     * (consistent with the Wave-1/2/3 optional-surface skips). Skipped for a driver
     * that registers no observeScopedOp().
     */
    final public function test_connected_account_scoping_is_one_shot(): void
    {
        $observe = $this->observeScopedOp();

        if ($observe === null) {
            self::markTestSkipped('No observeScopedOp() registered for this driver.');
        }

        $driver = $this->makeDriver();

        self::assertInstanceOf(
            SupportsConnectedAccountScoping::class,
            $driver,
            'observeScopedOp() is registered but the driver does not implement SupportsConnectedAccountScoping.',
        );

        // Scope armed → the NEXT op observes it.
        $driver->forConnectedAccount('acct_conformance_scope');
        self::assertSame(
            'acct_conformance_scope',
            $observe($driver),
            'The scoped follow-up op did not observe the connected-account scope armed immediately before it.',
        );

        // One-shot: a SECOND op with no fresh scope observes null — the scope was
        // consumed and cleared by the first op.
        self::assertNull(
            $observe($driver),
            'The connected-account scope was not cleared after one op (one-shot semantics violated) — a cached driver would leak it onto an unrelated op.',
        );
    }

    private function capabilityByName(string $name): Capability
    {
        foreach (Capability::cases() as $capability) {
            if ($capability->name === $name) {
                return $capability;
            }
        }

        throw new \InvalidArgumentException("Unknown Capability::{$name}.");
    }
}
