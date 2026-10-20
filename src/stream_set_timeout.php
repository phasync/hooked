<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \stream_set_timeout()}.
 *
 * Not hooked for cooperative waiting -- setting a timeout never blocks -- but to track the
 * timeout it configures: phasync\hooked's own reads/writes need it to decide how long to wait
 * ({@see streamTimeout()}), but current PHP gives no public way to read it back from the stream
 * itself (see the README's "Deviations" section). So this package records it independently, in
 * {@see streamTimeoutTable()}, keyed by {@see \get_resource_id()}.
 * {@see \phasync\hooked\fclose()} drops the entry again when the stream closes, since resource
 * ids are reused.
 */
function stream_set_timeout(mixed $stream, int $seconds, int $microseconds = 0): bool
{
    $result = \stream_set_timeout($stream, $seconds, $microseconds);
    if ($result) {
        $table = &streamTimeoutTable();
        $table[\get_resource_id($stream)] = $seconds + $microseconds / 1_000_000;
    }

    return $result;
}
