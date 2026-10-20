<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \proc_close()}.
 *
 * The native function waits for the process to exit if it has not already, then returns its
 * exit code -- that wait is the one genuinely blocking part. There is no file descriptor to wait
 * on for "a process exited" (unlike a stream), so this polls the same way phasync's own
 * {@see \phasync\Util\ProcessRunner::stop()} does: `proc_get_status()` with a phasync backoff.
 * `proc_get_status()` itself reaps the child with a non-blocking `waitpid()` the moment it exits
 * and caches the exit code, so once this loop sees `running: false`, the final native
 * `proc_close()` call only returns that cached code and closes the handle -- it cannot block.
 */
function proc_close(mixed $process): int
{
    if (!inCoroutine()) {
        return \proc_close($process);
    }

    $delay = 0.001;
    while (\proc_get_status($process)['running']) {
        \phasync::sleep($delay);
        $delay = \min($delay * 2, 0.05);
    }

    return \proc_close($process);
}
