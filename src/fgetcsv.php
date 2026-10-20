<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \fgetcsv()}.
 *
 * Built on {@see hookedRead()}: see its docblock for the rules this follows (and the one case,
 * a read split across more than one socket read -- here, a quoted field spanning more than one
 * socket read -- it cannot reproduce exactly).
 */
function fgetcsv(mixed $stream, ?int $length = null, string $separator = ',', string $enclosure = '"', string $escape = '\\'): array|false
{
    return hookedRead($stream, static fn () => \fgetcsv($stream, $length, $separator, $enclosure, $escape));
}
