<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \passthru()}.
 *
 * Only stdout is captured; stderr is inherited straight from this process to the child (same as
 * native `passthru()`, confirmed empirically). Runs `$command` through `\proc_open()` exactly as
 * the native function does internally (a string command takes the `/bin/sh -c` path), with
 * descriptor 1 captured and 0/2 pointed at `\STDIN`/`\STDERR` so they are inherited rather than
 * piped -- the same technique {@see \phasync\hooked\popen()} uses. Stdout is read to EOF
 * cooperatively with {@see hookedReadLoop()}, echoing each chunk immediately and completely
 * unmodified as it arrives (confirmed empirically: unlike `exec()`/`system()`, native `passthru()`
 * applies no trimming of any kind). The process is then reaped the same way
 * {@see \phasync\hooked\proc_close()} does (poll `proc_get_status()` with a phasync backoff, then
 * `proc_close()` for the exit code).
 *
 * Returns `null` on success, matching native `passthru()` regardless of the command's own exit
 * code. Returns `false` only if the process could not be started at all -- confirmed empirically
 * to be essentially unreachable through a real shell command (`sh -c anything` always "runs" even
 * when `anything` fails, producing a normal nonzero exit via `sh` itself and a message on the
 * inherited stderr, not a `proc_open()` failure) -- the same caveat the native function has.
 */
function passthru(string $command, &$result_code = null): ?false
{
    if (!inCoroutine()) {
        return \passthru($command, $result_code);
    }

    $descriptorSpec = [0 => \STDIN, 1 => ['pipe', 'w'], 2 => \STDERR];
    $process = \proc_open($command, $descriptorSpec, $pipes);
    if (false === $process) {
        return false;
    }

    hookedReadLoop($pipes[1], null, static function (string $chunk): void {
        echo $chunk;
    });
    \fclose($pipes[1]);

    $delay = 0.001;
    while (\proc_get_status($process)['running']) {
        \phasync::sleep($delay);
        $delay = \min($delay * 2, 0.05);
    }
    $result_code = \proc_close($process);

    return null;
}
