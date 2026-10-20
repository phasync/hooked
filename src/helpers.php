<?php

namespace phasync\hooked;

/**
 * Internal plumbing shared by the phasync\hooked replacements.
 *
 * Not part of the public API: phasync-babel never rewrites calls to these, and they are not
 * listed in map.php.
 *
 * @internal
 */

/**
 * True while running inside a coroutine (a Fiber phasync started). This is exactly the check
 * phasync::sleep() etc. use internally ({@see \phasync::getFiber()}): outside of one, every
 * hooked function must behave exactly like the native one it replaces.
 */
function inCoroutine(): bool
{
    return null !== \Fiber::getCurrent();
}

/**
 * True for a stream that cannot block: a plain file (rule 5), or a stream the caller already
 * put in non-blocking mode themselves (rule 4) -- the native call is used for both, unchanged.
 */
function streamNeverBlocks(array $meta): bool
{
    return 'plainfile' === ($meta['wrapper_type'] ?? null) || !$meta['blocked'];
}

/**
 * Runs `$fn` with `$stream` temporarily switched to non-blocking mode, then restores the mode
 * it had before -- also when `$fn` throws (rule 4). Used around the one native call that is made
 * once phasync has confirmed the stream is ready, so that call cannot block.
 *
 * @template T
 *
 * @param \Closure():T $fn
 *
 * @return T
 */
function withNonBlocking(mixed $stream, \Closure $fn): mixed
{
    \stream_set_blocking($stream, false);
    try {
        return $fn();
    } finally {
        \stream_set_blocking($stream, true);
    }
}

/**
 * The read-side wrapper every hooked stream-reading function (fread, fgets, fgetc, fgetcsv,
 * stream_get_contents, stream_get_line, fpassthru) is built on.
 *
 * Outside a coroutine, on a stream that never blocks, or with data already sitting in PHP's
 * read buffer (rule 6), `$nativeCall` runs directly. Otherwise the stream is switched to
 * non-blocking, phasync::readable() waits for data, `$nativeCall` runs (now unable to block),
 * and the stream is switched back to blocking.
 *
 * Streams created by {@see \stream_set_timeout()} have no public way to report the timeout
 * that was configured (`stream_get_meta_data()` dropped the `sec`/`usec` keys; the value lives
 * only in the stream's internal C state) -- see the "Deviations" section of the README. The wait
 * here is therefore unbounded: it is the one documented place hooked reads do not reproduce a
 * configured `stream_set_timeout()` deadline.
 *
 * @template T
 *
 * @param resource     $stream
 * @param \Closure():T $nativeCall
 *
 * @return T
 */
function hookedRead(mixed $stream, \Closure $nativeCall): mixed
{
    if (!inCoroutine()) {
        return $nativeCall();
    }
    $meta = \stream_get_meta_data($stream);
    if (streamNeverBlocks($meta) || $meta['unread_bytes'] > 0) {
        return $nativeCall();
    }

    return withNonBlocking($stream, function () use ($stream, $nativeCall) {
        \phasync::readable($stream);

        return $nativeCall();
    });
}

/**
 * The write-side counterpart of {@see hookedRead()}, for fwrite/fputs and the write half of
 * stream_copy_to_stream. There is no write-buffer equivalent of rule 6: a write always waits
 * for room when the stream would otherwise block.
 *
 * @template T
 *
 * @param resource     $stream
 * @param \Closure():T $nativeCall
 *
 * @return T
 */
function hookedWrite(mixed $stream, \Closure $nativeCall): mixed
{
    if (!inCoroutine()) {
        return $nativeCall();
    }
    $meta = \stream_get_meta_data($stream);
    if (streamNeverBlocks($meta)) {
        return $nativeCall();
    }

    return withNonBlocking($stream, function () use ($stream, $nativeCall) {
        \phasync::writable($stream);

        return $nativeCall();
    });
}
