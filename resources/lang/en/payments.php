<?php

declare(strict_types=1);

return [

    // GatewayConfigurationException
    'gateway_undefined' => "Payment gateway [:gateway] is not defined in config('payments.gateways').",
    'gateway_missing_driver' => "Payment gateway [:gateway] is missing a 'driver' class.",
    'flow_undefined' => "Payment flow [:flow] is not defined in config('payments.flows').",

    // GatewaySdkMissing
    'sdk_missing' => 'The [:gateway] gateway requires the [:package] SDK. Install it with: :command',

    // UnsupportedCapability
    'unsupported_capability' => 'Gateway [:gateway] does not support the [:capability] capability.',

    // PaymentDeclinedException
    'payment_declined' => 'The payment was declined.',

    // GatewayUnavailableException
    'gateway_unavailable' => 'Gateway [:gateway] is temporarily unavailable: :reason. This request is safe to retry with the same idempotency key.',

    // IdempotencyConflictException
    'idempotency_conflict' => 'Idempotency key [:key] was reused with different request parameters.',

    // WebhookSignatureException
    'webhook_signature' => 'Webhook signature verification failed for gateway [:gateway]. :reason',

    // UnmappedGatewayStatus
    'unmapped_status' => 'Gateway [:gateway] returned an unmapped status [:status].',

];
