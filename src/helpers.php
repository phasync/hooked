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
 * True for a stream that cannot block: a plain file (rule 5), an in-memory stream (`php://memory`,
 * `php://temp`: not backed by a real file descriptor, so there is nothing for phasync's poller to
 * wait on -- also the case phasync::readable()/writable() themselves call out as never waiting),
 * or a stream the caller already put in non-blocking mode themselves (rule 4). The native call is
 * used for all three, unchanged, with no wait and no blocking-mode toggle at all.
 */
function streamNeverBlocks(mixed $stream): bool
{
    $meta = \stream_get_meta_data($stream);

    return 'plainfile' === ($meta['wrapper_type'] ?? null)
        || \in_array($meta['stream_type'] ?? null, ['MEMORY', 'TEMP'], true)
        || !$meta['blocked'];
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
 * The read-side wrapper every hooked stream-reading function that reads *one value* (fread,
 * fgets, fgetc, fgetcsv, stream_get_line) is built on.
 *
 * Outside a coroutine, on a stream that never blocks (`streamNeverBlocks()`), or with data
 * already sitting in PHP's read buffer (rule 6), `$nativeCall` runs directly -- no wait, no
 * blocking-mode change. Otherwise the stream is switched to non-blocking, phasync::readable()
 * waits for data, `$nativeCall` runs (now unable to block), and the stream is switched back.
 *
 * A caller of `$nativeCall` that needs more than one native read to produce its one value (a
 * line split across two socket reads, say) only sees what had arrived by the time of the wait --
 * see the README's "Deviations" section.
 *
 * Streams created by {@see \stream_set_timeout()} have no public way to report the timeout
 * that was configured (`stream_get_meta_data()` dropped the `sec`/`usec` keys; the value lives
 * only in the stream's internal C state) -- also in the README. The wait here is therefore
 * unbounded: it is the one documented place hooked reads do not reproduce a configured
 * `stream_set_timeout()` deadline.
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
    if (!inCoroutine() || streamNeverBlocks($stream) || \stream_get_meta_data($stream)['unread_bytes'] > 0) {
        return $nativeCall();
    }

    return withNonBlocking($stream, function () use ($stream, $nativeCall) {
        \phasync::readable($stream);

        return $nativeCall();
    });
}

/**
 * The write-side counterpart of {@see hookedRead()}, for fwrite/fputs. There is no write-buffer
 * equivalent of rule 6: a write always waits for room when the stream would otherwise block.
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
    if (!inCoroutine() || streamNeverBlocks($stream)) {
        return $nativeCall();
    }

    return withNonBlocking($stream, function () use ($stream, $nativeCall) {
        \phasync::writable($stream);

        return $nativeCall();
    });
}

/**
 * Reads `$stream` in chunks, passing each to `$onChunk`, until `$maxLength` bytes have been
 * read (unbounded when null) or the stream ends, and returns the number of bytes read. Outside
 * a coroutine, or on a stream that never blocks (`streamNeverBlocks()`), reads it all with one
 * native call instead, exactly as the function built on this would on its own.
 *
 * This is for the functions that read *until a condition*, not one value: `stream_get_contents()`
 * (until `$length` or EOF), `fpassthru()` and the read half of `stream_copy_to_stream()` (until
 * EOF). Unlike {@see hookedRead()}, a single wait-then-native-call cannot reproduce that: the one
 * native call, once the stream is non-blocking, would itself loop internally reading once and
 * return early at whatever had arrived so far, never reaching real EOF (confirmed empirically: a
 * non-blocking `stream_get_contents()` on a socket with no more data queued returns what is there
 * and leaves `feof()` false). So this loops the way {@see \phasync\io::file_get_contents()} does:
 * wait for readability only when PHP's own read buffer is empty (rule 6), then one `fread()`
 * chunk that cannot block, repeated until done.
 *
 * @param resource              $stream
 * @param \Closure(string):void $onChunk called with each chunk read, in order
 */
function hookedReadLoop(mixed $stream, ?int $maxLength, \Closure $onChunk): int
{
    if (!inCoroutine() || streamNeverBlocks($stream)) {
        $chunk = \stream_get_contents($stream, $maxLength);
        if (false === $chunk || '' === $chunk) {
            return 0;
        }
        $onChunk($chunk);

        return \strlen($chunk);
    }

    return withNonBlocking($stream, function () use ($stream, $maxLength, $onChunk) {
        $total = 0;
        $chunkSize = 65536;
        while (null === $maxLength || $total < $maxLength) {
            if (\feof($stream)) {
                break;
            }
            if (0 === \stream_get_meta_data($stream)['unread_bytes']) {
                \phasync::readable($stream);
            }
            $want = null === $maxLength ? $chunkSize : \min($chunkSize, $maxLength - $total);
            $chunk = \fread($stream, $want);
            if (false === $chunk || '' === $chunk) {
                break;
            }
            $total += \strlen($chunk);
            $onChunk($chunk);
        }

        return $total;
    });
}

/**
 * Writes the whole of `$data` to `$stream`, waiting for room whenever a chunk's `fwrite()`
 * accepts less than all of it. Outside a coroutine, or on a stream that never blocks
 * (`streamNeverBlocks()`), writes it all with one native call instead. Used by the write half of
 * `stream_copy_to_stream()`, where a single `fwrite()` of a whole chunk (rule 3) may need several
 * native calls to place all of it, each preceded by its own wait.
 *
 * @param resource $stream
 *
 * @return int the number of bytes written, which is `strlen($data)` unless the stream failed
 */
function hookedWriteLoop(mixed $stream, string $data): int
{
    if (!inCoroutine() || streamNeverBlocks($stream)) {
        $written = \fwrite($stream, $data);

        return false === $written ? 0 : $written;
    }

    return withNonBlocking($stream, function () use ($stream, $data) {
        $total = 0;
        $length = \strlen($data);
        while ($total < $length) {
            \phasync::writable($stream);
            $written = \fwrite($stream, \substr($data, $total));
            if (false === $written || 0 === $written) {
                break;
            }
            $total += $written;
        }

        return $total;
    });
}
