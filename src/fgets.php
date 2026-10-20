<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \fgets()}.
 *
 * Built on {@see hookedRead()}: see its docblock for the rules this follows (and the one case,
 * a read split across more than one socket read, it cannot reproduce exactly).
 */
function fgets(mixed $stream, ?int $length = null): string|false
{
    return hookedRead($stream, static fn () => \fgets($stream, $length));
}
