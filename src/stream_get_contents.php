<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \stream_get_contents()}.
 *
 * Builds the result from chunks read with {@see hookedReadLoop()}, since reading "until `$length`
 * or EOF" cannot be done with one native call once the stream is non-blocking (see that
 * function's docblock). `$offset`, when not -1, seeks first: with `fseek()` on a seekable stream
 * (never blocks), or -- the native function falls back to this for a stream that cannot seek --
 * by reading and discarding bytes the same way.
 */
function stream_get_contents(mixed $stream, ?int $length = null, int $offset = -1): string|false
{
    if (!inCoroutine() || streamNeverBlocks($stream)) {
        return \stream_get_contents($stream, $length, $offset);
    }

    if (-1 !== $offset) {
        if (\stream_get_meta_data($stream)['seekable'] ?? false) {
            \fseek($stream, $offset, \SEEK_SET);
        } else {
            hookedReadLoop($stream, $offset, static function (): void {});
        }
    }

    $result = '';
    hookedReadLoop($stream, $length, function (string $chunk) use (&$result): void {
        $result .= $chunk;
    });

    return $result;
}
