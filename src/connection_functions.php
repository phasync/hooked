<?php

namespace phasync\hooked;

/**
 * Cooperative replacements for {@see \connection_aborted()} and {@see \connection_status()}.
 *
 * Outside a request: native. Inside one: `$sapi->connection_aborted()` (when present) and the
 * request's own aborted flag ({@see RequestState::$connectionAborted}, set the moment a write to
 * `$sapi->output()` fails -- see {@see ensureWriter()}) -- either one being true reports aborted.
 * `CONNECTION_TIMEOUT` is never reported (this package has no notion of a script time limit
 * distinct from a dead connection); see the README's "Deviations" section.
 */
function connection_aborted(): int
{
    $state = currentRequestState();
    if (null === $state) {
        return \connection_aborted();
    }

    return isConnectionAborted($state) ? \CONNECTION_ABORTED : \CONNECTION_NORMAL;
}

function connection_status(): int
{
    $state = currentRequestState();
    if (null === $state) {
        return \connection_status();
    }

    return isConnectionAborted($state) ? \CONNECTION_ABORTED : \CONNECTION_NORMAL;
}

function isConnectionAborted(RequestState $state): bool
{
    if ($state->connectionAborted) {
        return true;
    }
    if (\method_exists($state->sapi, 'connection_aborted') && $state->sapi->connection_aborted()) {
        $state->connectionAborted = true;

        return true;
    }

    return false;
}
