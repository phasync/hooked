<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \pcntl_waitpid()}.
 *
 * There is no file descriptor for "a child process changed state" to wait on (unlike a stream),
 * so -- the same backoff-polling idea as {@see \phasync\hooked\flock()}, which turns a blocking
 * `flock()` into repeated `LOCK_NB` attempts -- a blocking wait is turned into repeated `WNOHANG`
 * probes with a phasync backoff (doubling from 1 ms up to 50 ms) between them, letting other
 * coroutines run while this one waits for the given child to change state.
 *
 * A request that is already `WNOHANG` cannot block the process either way, so it is passed
 * straight to the native function even inside a coroutine.
 */
function pcntl_waitpid(int $process_id, &$status, int $flags = 0, &$resource_usage = []): int
{
    if (!inCoroutine() || ($flags & \WNOHANG)) {
        return \pcntl_waitpid($process_id, $status, $flags, $resource_usage);
    }

    $delay = 0.001;
    while (true) {
        $result = \pcntl_waitpid($process_id, $status, $flags | \WNOHANG, $resource_usage);
        if (0 !== $result) {
            return $result; // the pid (a state change happened) or -1 (error)
        }
        \phasync::sleep($delay);
        $delay = \min($delay * 2, 0.05);
    }
}
