<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \shell_exec()}.
 *
 * Only stdout is captured; stderr is inherited straight from this process to the child (same as
 * native `shell_exec()`, confirmed empirically). Runs `$command` through `\proc_open()` exactly as
 * the native function does internally (a string command takes the `/bin/sh -c` path), with
 * descriptor 1 captured and 0/2 pointed at `\STDIN`/`\STDERR` so they are inherited rather than
 * piped -- the same technique {@see \phasync\hooked\popen()} uses. Stdout is read to EOF
 * cooperatively with {@see hookedReadLoop()}, then the process is reaped the same way
 * {@see \phasync\hooked\proc_close()} does (poll `proc_get_status()` with a phasync backoff, then
 * `proc_close()`); the exit code is discarded because the native function has no `$result_code`
 * parameter either.
 *
 * Confirmed empirically and preserved here: the raw captured stdout is returned completely
 * unmodified (no trimming at all, unlike `exec()`/`system()`) -- except that an entirely empty
 * capture returns `null`, not `''`.
 */
function shell_exec(string $command): string|false|null
{
    if (!inCoroutine()) {
        return \shell_exec($command);
    }

    $descriptorSpec = [0 => \STDIN, 1 => ['pipe', 'w'], 2 => \STDERR];
    $process = \proc_open($command, $descriptorSpec, $pipes);
    if (false === $process) {
        return false;
    }

    $buffer = '';
    hookedReadLoop($pipes[1], null, static function (string $chunk) use (&$buffer): void {
        $buffer .= $chunk;
    });
    \fclose($pipes[1]);

    $delay = 0.001;
    while (\proc_get_status($process)['running']) {
        \phasync::sleep($delay);
        $delay = \min($delay * 2, 0.05);
    }
    \proc_close($process);

    return '' === $buffer ? null : $buffer;
}
