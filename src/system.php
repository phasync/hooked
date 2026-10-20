<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \system()}.
 *
 * Only stdout is captured; stderr is inherited straight from this process to the child (same as
 * native `system()`, confirmed empirically). Runs `$command` through `\proc_open()` exactly as the
 * native function does internally (a string command takes the `/bin/sh -c` path), with descriptor
 * 1 captured and 0/2 pointed at `\STDIN`/`\STDERR` so they are inherited rather than piped -- the
 * same technique {@see \phasync\hooked\popen()} uses. Stdout is read to EOF cooperatively with
 * {@see hookedReadLoop()}; each chunk is echoed immediately (confirmed empirically: native
 * `system()` streams stdout to the real output as it arrives, raw and untouched -- the same as
 * `passthru()`) while also being accumulated, because the return value still needs the whole
 * capture to compute. The process is then reaped the same way {@see \phasync\hooked\proc_close()}
 * does (poll `proc_get_status()` with a phasync backoff, then `proc_close()` for the exit code).
 *
 * The return value uses the exact same algorithm as {@see \phasync\hooked\exec()}'s `$output`
 * (confirmed empirically): split the accumulated capture on `"\n"`, drop exactly one trailing
 * empty segment if it ended in `"\n"`, `rtrim()` each remaining line, and take the last one (or
 * `''` if there were none) -- this is computed only for the return value; the echoed bytes
 * themselves are never trimmed.
 *
 * The last-line lookup uses an explicit `null === array_key_last(...)` check rather than
 * `$array[array_key_last($array)] ?? ''`: on an empty array the latter indexes with a `null` key,
 * which PHP 8.5 deprecates ("Using null as array offset"). Native `system()` raises no such
 * notice on empty output, so this avoids one too.
 */
function system(string $command, &$result_code = null): string|false
{
    if (!inCoroutine()) {
        return \system($command, $result_code);
    }

    $descriptorSpec = [0 => \STDIN, 1 => ['pipe', 'w'], 2 => \STDERR];
    $process = \proc_open($command, $descriptorSpec, $pipes);
    if (false === $process) {
        return false;
    }

    $buffer = '';
    hookedReadLoop($pipes[1], null, static function (string $chunk) use (&$buffer): void {
        echo $chunk;
        $buffer .= $chunk;
    });
    \fclose($pipes[1]);

    $delay = 0.001;
    while (\proc_get_status($process)['running']) {
        \phasync::sleep($delay);
        $delay = \min($delay * 2, 0.05);
    }
    $result_code = \proc_close($process);

    $lines = \explode("\n", $buffer);
    if ('' === $lines[\array_key_last($lines)]) {
        \array_pop($lines);
    }
    $lines = \array_map(static fn (string $line): string => \rtrim($line), $lines);

    $lastKey = \array_key_last($lines);

    return null === $lastKey ? '' : $lines[$lastKey];
}
