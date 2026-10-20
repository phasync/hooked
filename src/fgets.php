<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \fgets()}.
 *
 * Built on {@see hookedLineRead()}: accumulates native `fgets()` calls (waiting for readability
 * between them) until a line ending is found, `$length` is reached, or EOF -- the native
 * function's own blocking behaviour, confirmed empirically to span more than one underlying
 * socket read when the line arrives in pieces.
 *
 * `fgets()`'s own `$length` allows `$length - 1` bytes (confirmed empirically); a `$length` of
 * 0 or less is not something to wait for -- the native function throws a `ValueError`, so it is
 * called directly to reproduce that exactly.
 */
function fgets(mixed $stream, ?int $length = null): string|false
{
    if (null !== $length && $length <= 0) {
        return \fgets($stream, $length);
    }

    $maxBytes = null === $length ? null : $length - 1;

    return hookedLineRead(
        $stream,
        $maxBytes,
        static fn (?int $remaining): string|false => \fgets($stream, null === $remaining ? null : $remaining + 1),
        static fn (string $buffer): bool => \str_ends_with($buffer, "\n")
    );
}
