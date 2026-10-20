<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \fread()}.
 *
 * Built on {@see hookedRead()}: see its docblock for the rules this follows (and the one case,
 * a read split across more than one socket read, it cannot reproduce exactly).
 */
function fread(mixed $stream, int $length): string|false
{
    return hookedRead($stream, static fn () => \fread($stream, $length));
}
