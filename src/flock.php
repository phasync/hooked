<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \flock()}.
 *
 * Outside a coroutine, or for a request that is already non-blocking (`LOCK_NB`), calls the
 * native function directly: it cannot block the process either way. Otherwise the native OS
 * `flock()` call itself gives no fd to wait on, so a blocking request is turned into repeated
 * `LOCK_NB` attempts with a phasync backoff (doubling from 1 ms up to 50 ms) between them, letting
 * other coroutines run while this one waits for the lock.
 */
function flock(mixed $stream, int $operation, ?int &$would_block = null): bool
{
    if (!inCoroutine() || ($operation & \LOCK_NB)) {
        return \flock($stream, $operation, $would_block);
    }

    $delay = 0.001;
    while (true) {
        $result = \flock($stream, $operation | \LOCK_NB, $would_block);
        if ($result || !$would_block) {
            return $result;
        }
        \phasync::sleep($delay);
        $delay = \min($delay * 2, 0.05);
    }
}
