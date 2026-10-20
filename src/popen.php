<?php

namespace phasync\hooked;

/**
 * The association between a stream `popen()` returned and the `proc_open()` process resource
 * backing it, so `pclose()` can poll that process cooperatively. Keyed by `get_resource_id()`
 * of the pipe stream; `popen()` adds an entry, `pclose()` removes it.
 *
 * @return array<int, resource>
 */
function &popenProcessTable(): array
{
    static $table = [];

    return $table;
}

/**
 * Cooperative replacement for {@see \popen()}.
 *
 * PHP's `popen()` is a thin wrapper over `proc_open()`: a string `$command` already runs through
 * `/bin/sh -c`, same as the native function, and the two standard descriptors `$mode` does not
 * capture are inherited from this process (confirmed empirically: a child's stderr under
 * `popen($command, 'r')` reaches this process's own stderr, not the returned pipe) -- done here
 * with `\STDIN`/`\STDOUT`/`\STDERR` as the descriptor spec entries for "inherit".
 *
 * There is no public way to poll a `popen()` handle for whether its process has exited without
 * reaping it (`pclose()` is the only such operation, and it is exactly the blocking call this
 * package exists to replace) -- so `popen()` is reimplemented on `proc_open()`, whose process
 * resource *can* be polled with `proc_get_status()`, and the association is recorded in
 * {@see popenProcessTable()} for `pclose()` to use.
 */
function popen(string $command, string $mode): mixed
{
    $capture = \str_starts_with($mode, 'r') ? 1 : 0;
    $descriptorSpec = [0 => \STDIN, 1 => \STDOUT, 2 => \STDERR];
    $descriptorSpec[$capture] = ['pipe', 1 === $capture ? 'w' : 'r'];

    $process = \proc_open($command, $descriptorSpec, $pipes);
    if (false === $process) {
        return false;
    }

    $pipe = $pipes[$capture];
    $table = &popenProcessTable();
    $table[\get_resource_id($pipe)] = $process;

    return $pipe;
}

/**
 * Cooperative replacement for {@see \pclose()}.
 *
 * For a stream `popen()` (the one above) returned, polls the `proc_open()` process it recorded
 * in {@see popenProcessTable()} the same way {@see \phasync\hooked\proc_close()} does, then
 * closes the process (which, confirmed empirically, closes the associated pipe along with it --
 * an explicit `fclose()` of an already-`proc_close()`d pipe throws a `TypeError`, so this does
 * not also call it). For any other stream -- not created by this package's
 * `popen()`, which should not happen once phasync-babel has rewritten both calls, but rule 8
 * says misuse fails loudly rather than being guarded against -- falls back to the native
 * function outright, exactly as calling it on an invalid handle natively would.
 */
function pclose(mixed $handle): int
{
    $id = \is_resource($handle) ? \get_resource_id($handle) : null;
    $table = &popenProcessTable();
    if (null === $id || !isset($table[$id])) {
        return \pclose($handle);
    }
    $process = $table[$id];
    unset($table[$id]);

    if (inCoroutine()) {
        $delay = 0.001;
        while (\proc_get_status($process)['running']) {
            \phasync::sleep($delay);
            $delay = \min($delay * 2, 0.05);
        }
    }

    return \proc_close($process); // also closes $handle (confirmed empirically)
}
