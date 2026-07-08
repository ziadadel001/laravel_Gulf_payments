<?php

declare(strict_types=1);

namespace Gulf\Payments\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The dedupe + audit row for an ingested gateway webhook (the
 * payment_webhook_events table, migrated in M0).
 *
 * The (gateway, event_id) unique index is the durable dedupe slot. The webhook
 * ingress (WebhookController) consumes a slot via insertOrIgnore ONLY after a
 * successful, persisted state transition (SPEC §5.4) — a webhook that races
 * ahead of its payment row never burns the slot, so its redelivery still applies.
 *
 * @property int $id
 * @property string $event_id
 * @property string $gateway
 * @property string $type
 * @property array<string, mixed>|null $payload
 * @property ?Carbon $processed_at
 * @property ?Carbon $created_at
 * @property ?Carbon $updated_at
 */
class WebhookEvent extends Model
{
    protected $table = 'payment_webhook_events';

    /**
     * All writes flow through the controller with a controlled attribute set.
     *
     * @var list<string>
     */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'processed_at' => 'datetime',
        ];
    }
}
