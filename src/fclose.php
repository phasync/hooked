<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \fclose()}.
 *
 * Not hooked for cooperative waiting -- closing a stream never blocks -- but purely to drop
 * `$stream`'s entry from {@see streamTimeoutTable()}, if
 * {@see \phasync\hooked\stream_set_timeout()} recorded one: resource ids are reused once a
 * stream closes, and an unrelated later stream that happens to get the same id must not inherit
 * a stale timeout. Checks `is_resource()` first rather than letting `get_resource_id()` validate
 * `$stream`, so that invalid input still produces exactly the native function's own error
 * (`get_resource_id()`'s own wording differs) -- the native call below is what raises it.
 */
function fclose(mixed $stream): bool
{
    if (\is_resource($stream)) {
        $table = &streamTimeoutTable();
        unset($table[\get_resource_id($stream)]);
    }

    return \fclose($stream);
}
