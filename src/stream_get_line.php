<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \stream_get_line()}.
 *
 * Built on {@see hookedRead()}: see its docblock for the rules this follows (and the one case,
 * a read split across more than one socket read -- here, `$ending` not yet having arrived -- it
 * cannot reproduce exactly).
 */
function stream_get_line(mixed $stream, int $length, string $ending = ''): string|false
{
    return hookedRead($stream, static fn () => \stream_get_line($stream, $length, $ending));
}
