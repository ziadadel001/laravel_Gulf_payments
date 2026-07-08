<?php

declare(strict_types=1);

namespace Gulf\Payments\Enums;

/**
 * The shape of a gateway-agnostic next action carried on a RedirectAction VO.
 *
 * A consumer can branch on this instead of sniffing whether a client secret is
 * present:
 *  - Redirect      → send the browser to $url with a GET.
 *  - RedirectPost  → POST $parameters to $url (some gateways require a form POST).
 *  - ClientConfirm → hand $clientSecret to the client-side SDK to finish (Stripe SCA).
 *
 * The property is nullable + trailing on RedirectAction so every existing caller
 * stays valid; flows stamp it explicitly when they build a RedirectAction.
 */
enum ActionType
{
    case Redirect;
    case RedirectPost;
    case ClientConfirm;
}
