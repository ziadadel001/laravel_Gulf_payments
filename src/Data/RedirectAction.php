<?php

declare(strict_types=1);

namespace Gulf\Payments\Data;

use Gulf\Payments\Enums\ActionType;

/**
 * The ONE gateway-agnostic "next action" shape for 3DS / SCA / redirect flows.
 *
 * A consumer writes a single handler against this VO regardless of gateway:
 * either redirect the browser to $url (optionally POSTing $parameters) or hand
 * $clientSecret to the client-side SDK to finish confirmation.
 *
 * $type classifies the action (Redirect / RedirectPost / ClientConfirm). It is a
 * TRAILING, nullable field so every existing caller stays valid; flows stamp it
 * explicitly (ClientConfirm when a client secret is present, Redirect otherwise).
 * Consumers may branch on $type but the $clientSecret !== null check remains a
 * valid fallback.
 */
final readonly class RedirectAction
{
    /**
     * @param  array<string, scalar|null>  $parameters
     */
    public function __construct(
        public string $url,
        public string $method = 'GET',
        public array $parameters = [],
        public ?string $clientSecret = null,
        public ?ActionType $type = null,
    ) {}
}
