<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \stream_set_timeout()}.
 *
 * Not hooked for cooperative waiting -- setting a timeout never blocks -- but to track the
 * timeout it configures: phasync\hooked's own reads/writes need it to decide how long to wait
 * ({@see streamTimeout()}), but current PHP gives no public way to read it back from the stream
 * itself (see the README's "Timeouts" section). So this package records it independently, in
 * {@see streamTimeoutTable()}, keyed by {@see \get_resource_id()}.
 * {@see \phasync\hooked\fclose()} drops the entry again when the stream closes, since resource
 * ids are reused.
 *
 * Calls {@see restoreStreamTimeout()} first, same as every other hooked function that waits on a
 * stream's timeout: if `$stream`'s native timeout is still forced to {@see nativeTimeoutProbe()}'s
 * tiny value from an earlier timeout, this puts the real one back before setting the new one
 * requested here. The native `stream_set_timeout()` call just below resets `timed_out` to `false`
 * as a side effect regardless, so this makes no difference to what the caller observes -- it is
 * here for the same reason every other entry point has it: so the forced-tiny value is never
 * left any longer than it has to be.
 */
function stream_set_timeout(mixed $stream, int $seconds, int $microseconds = 0): bool
{
    restoreStreamTimeout($stream);

    $result = \stream_set_timeout($stream, $seconds, $microseconds);
    if ($result) {
        $table = &streamTimeoutTable();
        $table[\get_resource_id($stream)] = $seconds + $microseconds / 1_000_000;
    }

    return $result;
}
