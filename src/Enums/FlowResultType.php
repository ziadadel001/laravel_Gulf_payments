<?php

declare(strict_types=1);

namespace Gulf\Payments\Enums;

/**
 * The kind of outcome a flow's initiate()/advance() produced, telling the
 * caller how to proceed without inspecting gateway internals.
 */
enum FlowResultType
{
    case Redirect;      // send the customer to RedirectAction::$url (hosted / redirect)
    case ClientAction;  // client-side SDK confirm required (e.g. Stripe SCA client_secret)
    case Pending;       // accepted, terminal state will arrive via webhook / poll
    case Completed;     // reached a successful, settled state synchronously
    case Failed;        // declined / errored terminal-for-this-attempt
}
