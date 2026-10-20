<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \fpassthru()}.
 *
 * Reads with {@see hookedReadLoop()} (fpassthru() reads to EOF, like stream_get_contents() with
 * no `$length`) and echoes each chunk as it arrives, the way the native function streams its
 * output rather than buffering it all first.
 */
function fpassthru(mixed $stream): int
{
    if (!inCoroutine() || streamNeverBlocks($stream)) {
        return \fpassthru($stream);
    }

    return hookedReadLoop($stream, null, static function (string $chunk): void {
        echo $chunk;
    });
}
