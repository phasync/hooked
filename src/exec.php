<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \exec()}.
 *
 * Only stdout is captured; stderr is inherited straight from this process to the child (confirmed
 * empirically -- native `exec()` does the same: a command's stderr output goes to the real stderr,
 * not into `$output`). Runs `$command` through `\proc_open()` exactly as the native function does
 * internally (a string command takes the `/bin/sh -c` path), with descriptor 1 captured and 0/2
 * pointed at `\STDIN`/`\STDERR` so they are inherited rather than piped -- the same technique
 * {@see \phasync\hooked\popen()} uses. Stdout is read to EOF cooperatively with
 * {@see hookedReadLoop()}, then the process is reaped the same way
 * {@see \phasync\hooked\proc_close()} does (poll `proc_get_status()` with a phasync backoff, then
 * `proc_close()` for the exit code).
 *
 * `$output` is built from the raw captured stdout with the exact algorithm the native function
 * uses (confirmed empirically): split on `"\n"`, drop exactly one trailing empty segment if the
 * capture ended in `"\n"`, then `rtrim()` each remaining line (trailing whitespace only -- leading
 * whitespace is preserved). The return value is the last of those lines, or `''` if there were
 * none.
 *
 * Also confirmed empirically and preserved here: native `exec()` *appends* to `$output` rather
 * than replacing it when the caller already passed an array with elements, and coerces a `null`
 * (the default) to a fresh empty array even when the command produced no output at all.
 *
 * The last-line lookup uses an explicit `null === array_key_last(...)` check rather than
 * `$array[array_key_last($array)] ?? ''`: on an empty array the latter indexes with a `null` key,
 * which PHP 8.5 deprecates ("Using null as array offset"). Native `exec()` raises no such notice
 * on empty output, so this avoids one too.
 */
function exec(string $command, &$output = null, &$result_code = null): string|false
{
    if (!inCoroutine()) {
        return \exec($command, $output, $result_code);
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
    $result_code = \proc_close($process);

    $lines = \explode("\n", $buffer);
    if ('' === $lines[\array_key_last($lines)]) {
        \array_pop($lines);
    }
    $newLines = \array_map(static fn (string $line): string => \rtrim($line), $lines);

    if (!\is_array($output)) {
        $output = [];
    }
    foreach ($newLines as $line) {
        $output[] = $line;
    }

    $lastKey = \array_key_last($newLines);

    return null === $lastKey ? '' : $newLines[$lastKey];
}
