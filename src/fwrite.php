<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \fwrite()}.
 *
 * Built on {@see hookedWriteLoop()}: a *blocking* `fwrite()` writes everything asked of it,
 * waiting for room as needed, rather than returning a short write the way a non-blocking one
 * does -- confirmed empirically (filling a socket's send buffer, then releasing it from another
 * process mid-call, let an otherwise-blocked blocking `fwrite()` complete instead of returning
 * early). `$length`, when given, caps how much of `$data` is written, same as the native
 * function (a negative or zero `$length` writes nothing, confirmed empirically -- not the same
 * as `substr()`'s own handling of a negative length, so this does not simply delegate to
 * `substr()` for that case).
 */
function fwrite(mixed $stream, string $data, ?int $length = null): int|false
{
    if (null !== $length) {
        $data = $length <= 0 ? '' : \substr($data, 0, $length);
    }

    return hookedWriteLoop($stream, $data);
}

/**
 * Cooperative replacement for {@see \fputs()}, which is a plain alias of {@see \fwrite()} --
 * including here.
 */
function fputs(mixed $stream, string $data, ?int $length = null): int|false
{
    return fwrite($stream, $data, $length);
}
