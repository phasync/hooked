<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \proc_open()}.
 *
 * Starting a child process (fork/exec) is not a wait phasync needs to get involved in -- it is
 * fast and does not block the event loop in any way worth replacing, the same way phasync's own
 * {@see \phasync\Util\ProcessRunner} starts its child with a plain, direct `@\proc_open()` call.
 * The returned `$pipes` are left exactly as the native function made them (ordinary blocking
 * streams by default): reading or writing them is already covered by this package's own
 * `fread()`/`fwrite()`/etc. replacements once phasync-babel rewrites the caller's calls to those,
 * and the process handle itself is covered by `proc_close()`.
 */
function proc_open(array|string $command, array $descriptor_spec, &$pipes, ?string $cwd = null, ?array $env_vars = null, ?array $options = null): mixed
{
    return \proc_open($command, $descriptor_spec, $pipes, $cwd, $env_vars, $options);
}
