<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \stream_socket_accept()}.
 *
 * Outside a coroutine, calls the native function directly. Inside one, waits with
 * `phasync::readable()` until a connection is pending on the listening `$socket` (a listening
 * socket becomes readable, in that sense, exactly when `accept()` has something to return),
 * then makes one native call with an explicit zero timeout -- it already knows a connection is
 * pending, so that call cannot itself block. Confirmed empirically: native
 * `stream_socket_accept()` given an explicit numeric `$timeout` never touches the listening
 * socket's blocking mode either way, so nothing here needs to switch it and back (rule 4 is
 * satisfied by never touching the mode at all).
 *
 * `$timeout` null falls back to the `default_socket_timeout` ini setting, same as the native
 * function. A `phasync::readable()` timeout reproduces the native function's own timeout
 * result exactly (confirmed empirically): the warning
 * "stream_socket_accept(): Accept failed: Connection timed out", `false`, and `$peer_name`
 * left untouched -- native does not reset it to `null` on a timeout, it simply never gets
 * written.
 *
 * The native function has no declared return type (it returns a stream resource or `false`,
 * and PHP has no `resource` type), so this one omits one too, per rule 1.
 */
function stream_socket_accept(mixed $socket, ?float $timeout = null, &$peer_name = null)
{
    if (!inCoroutine() || streamNeverBlocks($socket) || 0.0 === (float) $timeout) {
        // A non-blocking listener, or a timeout of 0, never waits natively: exactly native
        return \stream_socket_accept($socket, $timeout, $peer_name);
    }
    // Try first: a pending connection is accepted without waiting
    $ready = [$socket];
    $none  = null;
    if (1 === \stream_select($ready, $none, $none, 0)) {
        return \stream_socket_accept($socket, 0, $peer_name);
    }

    try {
        \phasync::readable($socket, $timeout ?? (float) \ini_get('default_socket_timeout'));
    } catch (\phasync\TimeoutException) {
        \trigger_error('stream_socket_accept(): Accept failed: Connection timed out', \E_USER_WARNING);

        return false;
    }

    return \stream_socket_accept($socket, 0, $peer_name);
}
