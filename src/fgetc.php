<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \fgetc()}.
 *
 * Built on {@see hookedRead()}: see its docblock for the rules this follows. `fgetc()` reads
 * exactly one byte, so the "split across more than one socket read" case {@see hookedRead()}
 * documents cannot occur here -- a single byte is always either there or not.
 */
function fgetc(mixed $stream): string|false
{
    return hookedRead($stream, static fn () => \fgetc($stream));
}
