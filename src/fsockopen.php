<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \fsockopen()}.
 *
 * A thin wrapper around {@see connectAsync()} (shared with {@see stream_socket_client()}):
 * `fsockopen()` is natively just a `tcp://host:port` connect under the hood. The one thing
 * that differs is the text of the warning raised on failure -- the native function names the
 * raw `$hostname:$port` it was given, not the `tcp://`-prefixed address it connects with --
 * confirmed empirically to hold true even when `$hostname` already carries its own scheme
 * (e.g. `unix://...`): native still appends `:$port` to both the connect address and the
 * warning text in that case.
 *
 * `$timeout` null falls back to the `default_socket_timeout` ini setting, same as the native
 * function. The native function has no declared return type, so this one omits one too.
 */
function fsockopen(string $hostname, int $port = -1, &$error_code = null, &$error_message = null, ?float $timeout = null)
{
    if (!inCoroutine()) {
        return \fsockopen($hostname, $port, $error_code, $error_message, $timeout);
    }

    $address = (\str_contains($hostname, '://') ? $hostname : "tcp://{$hostname}") . ":{$port}";

    return connectAsync(
        $address,
        "fsockopen(): Unable to connect to {$hostname}:{$port}",
        $timeout,
        $error_code,
        $error_message,
        \STREAM_CLIENT_CONNECT,
        null
    );
}
