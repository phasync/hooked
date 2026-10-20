<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \stream_socket_client()}.
 *
 * Outside a coroutine, calls the native function directly. Inside one, connects
 * asynchronously (`STREAM_CLIENT_ASYNC_CONNECT`): the native call with that flag returns a
 * valid resource immediately, before the connection has actually succeeded or failed, so
 * `phasync::writable()` is used to wait for the connect attempt to resolve -- a connecting
 * socket becomes writable once it either establishes or fails (POSIX `connect()` semantics).
 * `ext-sockets`' `socket_get_option(..., SO_ERROR)` on the imported socket then reports which
 * one happened, and with what errno/errstr, exactly like the native blocking connect's own
 * `$error_code`/`$error_message` -- confirmed empirically to match for a real refused
 * connection (errno 111, "Connection refused"). This is a hard dependency on `ext-sockets`
 * being loaded; see the README's "Deviations" section.
 *
 * A `phasync::writable()` timeout (the connect attempt never resolves in time) reports the
 * same `$error_code`/`$error_message` the native function reports for a real connect timeout
 * (confirmed empirically against a non-routable address: errno 110, "Connection timed out").
 *
 * `$timeout` null falls back to the `default_socket_timeout` ini setting, same as the native
 * function.
 *
 * Confirmed empirically: a socket created with `STREAM_CLIENT_ASYNC_CONNECT` already reports
 * `stream_get_meta_data()['blocked'] === true`, both immediately and once connected -- same as
 * a plain blocking connect leaves it. So unlike the read/write hooks elsewhere in this package,
 * nothing here ever needs to switch the socket to non-blocking and back (rule 4 is satisfied by
 * never touching the mode at all).
 *
 * The native function has no declared return type (it returns a stream resource or `false`,
 * and PHP has no `resource` type), so this one omits one too, per rule 1.
 *
 * @see connectAsync() the implementation shared with {@see fsockopen()}
 */
function stream_socket_client(string $address, &$error_code = null, &$error_message = null, ?float $timeout = null, int $flags = \STREAM_CLIENT_CONNECT, $context = null)
{
    if (!inCoroutine()) {
        return \stream_socket_client($address, $error_code, $error_message, $timeout, $flags, $context);
    }

    return connectAsync(
        $address,
        "stream_socket_client(): Unable to connect to {$address}",
        $timeout,
        $error_code,
        $error_message,
        $flags,
        $context
    );
}

/**
 * Shared connect-asynchronously-then-wait logic for {@see stream_socket_client()} and
 * {@see fsockopen()} -- identical except for the text of the warning each one raises on
 * failure (the native functions differ there too: {@see fsockopen()}'s own warning names the
 * raw `host:port` it was given, not the `tcp://`-prefixed address it actually connects with).
 * Not in map.php: phasync-babel never rewrites calls to this directly, and it is not one of
 * the three replacements this package documents.
 *
 * @internal
 */
function connectAsync(string $address, string $warningPrefix, ?float $timeout, &$error_code, &$error_message, int $flags, $context): mixed
{
    $error_code = 0;
    $error_message = '';

    $socket = \stream_socket_client($address, $error_code, $error_message, $timeout, $flags | \STREAM_CLIENT_ASYNC_CONNECT, $context);
    if (false === $socket) {
        // The native call failed outright (e.g. a malformed address); its own warning already
        // fired, and $error_code/$error_message are already set by it.
        return false;
    }

    try {
        \phasync::writable($socket, $timeout ?? (float) \ini_get('default_socket_timeout'));
    } catch (\phasync\TimeoutException) {
        $error_code = 110;
        $error_message = 'Connection timed out';
        \trigger_error("{$warningPrefix} ({$error_message})", \E_USER_WARNING);

        return false;
    }

    $raw = \socket_import_stream($socket);
    $error_code = \socket_get_option($raw, \SOL_SOCKET, \SO_ERROR);
    if (0 !== $error_code) {
        $error_message = \socket_strerror($error_code);
        \trigger_error("{$warningPrefix} ({$error_message})", \E_USER_WARNING);

        return false;
    }

    return $socket;
}
