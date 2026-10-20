<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \fwrite()}.
 *
 * Built on {@see hookedWrite()}. A write that only partially fits (less than `$data` or
 * `$length` bytes written) is not retried here: that already matches the native function, which
 * also may write less than asked and leaves retrying to the caller.
 */
function fwrite(mixed $stream, string $data, ?int $length = null): int|false
{
    return hookedWrite($stream, static fn () => \fwrite($stream, $data, $length));
}

/**
 * Cooperative replacement for {@see \fputs()}, which is a plain alias of {@see \fwrite()} --
 * including here.
 */
function fputs(mixed $stream, string $data, ?int $length = null): int|false
{
    return fwrite($stream, $data, $length);
}
