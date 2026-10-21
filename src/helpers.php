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
 * it had before -- also when `$fn` throws (rule 4). Used around the native calls made once
 * phasync has confirmed the stream is ready, so those calls cannot block.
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
 * The timeout, in seconds, phasync\hooked's own waits on `$stream` should use, to reproduce what
 * a native timeout on it would do. `\PHP_FLOAT_MAX` means "no native timeout concept applies to
 * this stream": wait unbounded, the same as the native blocking call would.
 *
 * Current PHP gives no public way to read back a stream's configured `stream_set_timeout()`
 * value (`stream_get_meta_data()` dropped the `sec`/`usec` keys it once had; the value lives
 * only in the stream's internal C state -- confirmed empirically and in php-src, including that
 * not even `ext-sockets`' `socket_get_option(SO_RCVTIMEO)` sees it, since PHP implements the
 * timeout with its own `poll()`/`select()` in userland rather than the kernel socket option).
 * So phasync\hooked tracks it independently: {@see \phasync\hooked\stream_set_timeout()} records
 * what it's given, keyed by {@see \get_resource_id()}, in {@see streamTimeoutTable()}.
 *
 * A stream with no entry there (`stream_set_timeout()` was never called on it through this
 * package) falls back to the `default_socket_timeout` ini setting *only for a socket stream*
 * (`stream_get_meta_data()['stream_type']` containing `"socket"` -- confirmed empirically for
 * `stream_socket_pair()` ("generic_socket"), a TCP client/accepted connection ("tcp_socket/ssl",
 * also used for TLS), a UDP client ("udp_socket"), and a Unix socket ("unix_socket")). That ini
 * setting is what PHP itself applies to every socket stream that never had its timeout set
 * explicitly. A pipe (`proc_open()`/`popen()`) or `STDIN` reports `"STDIO"` instead (confirmed
 * empirically) and has no timeout concept at all natively -- `stream_set_timeout()` on one is a
 * confirmed no-op, returning `false` -- so this returns `\PHP_FLOAT_MAX` for those: wait
 * unbounded, same as a real blocking read on a pipe does.
 *
 * PHP reads the ini value once, at the moment a socket stream is created; this reads it fresh
 * every time instead, since there is no way to know a stream's creation time for one this
 * package did not itself open. In practice this only matters for code that changes
 * `default_socket_timeout` at runtime after opening streams, which is rare -- see the README's
 * "Deviations" section.
 */
function streamTimeout(mixed $stream): float
{
    $table = &streamTimeoutTable();
    $id = \get_resource_id($stream);
    if (isset($table[$id])) {
        return $table[$id];
    }

    $streamType = \stream_get_meta_data($stream)['stream_type'] ?? '';

    return \str_contains(\strtolower($streamType), 'socket')
        ? (float) \ini_get('default_socket_timeout')
        : \PHP_FLOAT_MAX;
}

/**
 * Restores `$stream`'s native timeout to what {@see streamTimeout()} says it really is, undoing
 * any lingering effect of a previous {@see nativeTimeoutProbe()} on it.
 *
 * {@see nativeTimeoutProbe()} deliberately leaves a stream's native timeout forced to a small
 * value after a timeout, since restoring it immediately would erase the very `timed_out` flag
 * that call exists to set. That leaves a window: between a hooked call timing out and whatever
 * uses the stream next, untranslated code (phasync itself, an excluded library) making a native
 * call directly on that same stream would see the forced-tiny timeout instead of the real one.
 * This closes that window as early as this package can: every hooked function that waits on a
 * stream's timeout calls this first, before anything else, so the native value is correct again
 * before any native call -- this package's own or, from then on, anyone else's -- is made.
 * Between the timeout and that next hooked call, the forced-tiny value is genuinely observable
 * to untranslated code; this package has no way to act any earlier than its own next call.
 *
 * A no-op (skips the native call entirely) for a stream `streamTimeout()` says has no native
 * timeout concept (`\PHP_FLOAT_MAX`, see its docblock) -- calling `stream_set_timeout()` on one
 * is already confirmed to do nothing, so this avoids the pointless call.
 */
function restoreStreamTimeout(mixed $stream): void
{
    $timeout = streamTimeout($stream);
    if (\PHP_FLOAT_MAX === $timeout) {
        return;
    }
    $seconds = (int) $timeout;
    $microseconds = (int) \round(($timeout - $seconds) * 1_000_000);
    \stream_set_timeout($stream, $seconds, $microseconds);
}

/**
 * The association between a stream's resource id and the timeout
 * {@see \phasync\hooked\stream_set_timeout()} recorded for it.
 *
 * @return array<int, float>
 */
function &streamTimeoutTable(): array
{
    static $table = [];

    return $table;
}

/**
 * One real, briefly-blocking native call on `$stream`, with its timeout forced to a small
 * non-zero value, run after phasync's own cooperative wait has already used up the stream's
 * real configured timeout without it becoming ready.
 *
 * There is no way to set `stream_get_meta_data()['timed_out']` directly from PHP: it is only
 * ever set by PHP's own internal `poll()`-with-timeout read/write path, the one a genuine
 * blocking call that times out goes through. So this engages that same path for real, deliberately
 * briefly: a *zero* timeout is specially treated by PHP as "don't wait at all" and confirmed
 * empirically to never set the flag, but a small non-zero one does, immediately, with nothing to
 * wait for since phasync already confirmed there's nothing ready. Whatever `$nativeCall` returns
 * from this is exactly what the native function returns for a genuine timeout, since this *is*
 * a genuine timeout, just a much shorter one than the stream's real configured timeout -- the
 * cooperative wait beforehand already accounted for that part of the wait, honouring the
 * timeout that matters without blocking the process for it.
 *
 * Deliberately does not restore the stream's own configured timeout afterwards:
 * `stream_set_timeout()` always resets `timed_out` back to `false` as a side effect of being
 * called at all (confirmed in php-src), so restoring here would erase the very flag this exists
 * to set, right before the caller of the hooked function is meant to observe it.
 * phasync\hooked's own waits never read this native attribute back (they use
 * {@see streamTimeoutTable()} instead), so this is harmless to this package's own later calls on
 * the same stream; a native call made directly on it from outside phasync\hooked afterwards is
 * the one place the forced-tiny value is observable -- see the README's "Deviations" section.
 *
 * Must be called with `$stream` already back in blocking mode ({@see withNonBlocking()}'s
 * `finally` already restores it before returning, by the time a caller reaches this).
 *
 * @template T
 *
 * @param \Closure():T $nativeCall
 *
 * @return T
 */
function nativeTimeoutProbe(mixed $stream, \Closure $nativeCall): mixed
{
    \stream_set_timeout($stream, 0, 1000);

    return $nativeCall();
}

/**
 * The read-side wrapper for the hooked functions that read *one value* in a single native call,
 * because the native function itself does, even when blocking (`fread()`, `fgetc()` -- confirmed
 * empirically: a blocking `fread()` given more bytes than have arrived yet returns the short
 * read instead of waiting for the rest, the same as it would non-blocking). `fgets()`,
 * `fgetcsv()` and `stream_get_line()` are built on {@see hookedLineRead()} instead, since their
 * native functions *do* keep reading until a real boundary (a line ending, a complete CSV
 * record) even when that takes more than one underlying read.
 *
 * Outside a coroutine, on a stream that never blocks (`streamNeverBlocks()`), or with data
 * already sitting in PHP's read buffer (rule 6), `$nativeCall` runs directly -- no wait, no
 * blocking-mode change. Otherwise the stream is switched to non-blocking and `$nativeCall` is
 * tried right away (rule 3): if that already has something to return -- a non-empty value, or
 * `fgetc()`'s own `false` at genuine EOF -- it returns immediately, exactly as the native
 * function would if data happened to already be there, without ever checking phasync's own
 * cancellation. Only when that attempt makes no progress (`fread()`'s `''`, `fgetc()`'s `false`,
 * neither at EOF: the non-blocking "nothing yet" signal both share with a plain "would block")
 * does `phasync::readable()` actually wait (for at most {@see streamTimeout()}), after which
 * `$nativeCall` runs once more (now something is there). If the wait times out,
 * {@see nativeTimeoutProbe()} reproduces the native function's own timeout result exactly,
 * including `timed_out`.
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
    restoreStreamTimeout($stream);

    if (!inCoroutine() || streamNeverBlocks($stream) || \stream_get_meta_data($stream)['unread_bytes'] > 0) {
        return $nativeCall();
    }

    $timeout = streamTimeout($stream);
    $timedOut = false;
    $result = withNonBlocking($stream, function () use ($stream, $nativeCall, $timeout, &$timedOut) {
        $value = $nativeCall();
        if (false !== $value && '' !== $value) {
            return $value;
        }
        if (\feof($stream)) {
            return $value; // genuine EOF: that is the real result, not "nothing yet"
        }
        try {
            \phasync::readable($stream, $timeout);
        } catch (\phasync\TimeoutException) {
            $timedOut = true;

            return null;
        }

        return $nativeCall();
    });

    return $timedOut ? nativeTimeoutProbe($stream, $nativeCall) : $result;
}

/**
 * The loop {@see \phasync\hooked\fgets()} is built on, and, through it, `fgetcsv()`'s own
 * per-line reads (a complete CSV record, including a quoted field spanning more than one line,
 * is assembled in `fgetcsv.php` itself from several calls to `fgets()`).
 *
 * `stream_get_line()` is *not* built on this: unlike `fgets()`, a non-blocking
 * `stream_get_line()` that cannot yet satisfy its own ending/length from what is currently
 * available returns `false` without consuming anything at all (confirmed empirically), where
 * `fgets()` in the same situation returns whatever partial data there is -- the opposite
 * assumption this loop's "`false` means EOF" rule relies on. `stream_get_line.php` has its own
 * loop for that reason -- see its docblock.
 *
 * Confirmed empirically this is necessary (not just a nicety): a non-blocking `fgets()` on a
 * socket that has `"hello world"` available but not yet the rest of the line returns
 * `"hello world"` with no trailing newline, where a blocking `fgets()` on the same socket waits
 * for the newline and returns the whole line in one call. Calling the native function again
 * after more has arrived picks up exactly where the stream position left off (confirmed: the two
 * partial reads concatenate to the identical string one blocking call would have returned), so
 * this loops: make one `$attempt()` call first (rule 3 -- confirmed empirically a non-blocking
 * `fgets()` with nothing at all available yet returns `false`, same as at genuine EOF;
 * `\feof($stream)` tells them apart). A real result (anything but that "nothing yet" `false`) is
 * appended and checked against `$isComplete()` right away, without any wait. Only "nothing yet"
 * makes this wait for readability, then try `$attempt()` again now that something should be
 * there. Stops once `$isComplete()` says the accumulated buffer is a finished result, genuine
 * EOF is reached, or `$maxBytes` is reached.
 *
 * `$maxBytes` is the *total* this call may ever accumulate, already converted to `fgets()`'s own
 * `$length - 1` convention by the caller (confirmed empirically) -- `$attempt()` is given how many
 * of those remain on each call, in that same already-converted unit, and must convert back to
 * whatever its own native function expects.
 *
 * phasync's own per-wait timeout ({@see streamTimeout()}) applies fresh to each individual wait
 * here, not as a shared, decreasing deadline across the whole accumulated read -- confirmed
 * empirically to match the native function: a configured timeout shorter than the *total* time
 * spent waiting, but longer than every individual gap between arrivals, does not make a native
 * blocking `fgets()` time out either.
 *
 * Outside a coroutine, or on a stream that never blocks, makes one `$attempt()` call with the
 * full `$maxBytes` and returns it directly, same as the native function would on its own.
 *
 * @param resource                      $stream
 * @param \Closure(?int):(string|false) $attempt    one native call for the next piece, given
 *                                                   how many more bytes it may read overall
 *                                                   (null: no cap)
 * @param \Closure(string):bool         $isComplete true once the accumulated buffer is itself a
 *                                                   finished result (found its boundary); always
 *                                                   false when there is no boundary to look for
 */
function hookedLineRead(mixed $stream, ?int $maxBytes, \Closure $attempt, \Closure $isComplete): string|false
{
    restoreStreamTimeout($stream);

    if (!inCoroutine() || streamNeverBlocks($stream)) {
        return $attempt($maxBytes);
    }

    $timeout = streamTimeout($stream);
    $buffer = '';
    $timedOut = false;

    withNonBlocking($stream, function () use ($stream, $maxBytes, $attempt, $isComplete, $timeout, &$buffer, &$timedOut) {
        while (null === $maxBytes || \strlen($buffer) < $maxBytes) {
            $remaining = null === $maxBytes ? null : $maxBytes - \strlen($buffer);
            $chunk = $attempt($remaining);
            if (false === $chunk) {
                if (\feof($stream)) {
                    return; // genuine EOF
                }
                // Nothing yet, not EOF: only now does a real wait -- and cancellation -- happen.
                try {
                    \phasync::readable($stream, $timeout);
                } catch (\phasync\TimeoutException) {
                    $timedOut = true;

                    return;
                }

                continue; // something should be there now; try $attempt() again
            }
            $buffer .= $chunk;
            if ($isComplete($buffer)) {
                return;
            }
        }
    });

    if ($timedOut) {
        $remaining = null === $maxBytes ? null : $maxBytes - \strlen($buffer);
        $chunk = nativeTimeoutProbe($stream, static fn () => $attempt($remaining));
        if (\is_string($chunk)) {
            $buffer .= $chunk;
        }
    }

    return '' === $buffer ? false : $buffer;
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
 * one `fread()` chunk first (rule 3); only when that returns nothing *and* `\feof($stream)` is
 * still false does it wait for readability, for at most {@see streamTimeout()} (fresh for each
 * wait, not a shared deadline, same as everywhere else in this package -- see
 * {@see hookedLineRead()}'s docblock), then try the same `fread()` again.
 *
 * On a timeout, stops and returns what had been read so far (after one more attempt via
 * {@see nativeTimeoutProbe()}, to pick up anything that arrived in the meantime and to set
 * `timed_out`) -- confirmed empirically to match `stream_get_contents()`/`fpassthru()`: a
 * timed-out call to either returns its partial content, not `false`.
 *
 * `stream_copy_to_stream()`, built on this for its read side, is the one caller that does *not*
 * want that: confirmed empirically it returns `false` on a timeout even though the bytes already
 * read did reach its destination (the same "real side effect, `false` return" shape
 * {@see hookedWriteLoop()} has) -- `$timedOut`, when given, is set to `true` in that case so
 * `stream_copy_to_stream.php` can tell the two situations apart and return accordingly; every
 * other caller ignores it.
 *
 * @param resource              $stream
 * @param \Closure(string):void $onChunk called with each chunk read, in order
 */
function hookedReadLoop(mixed $stream, ?int $maxLength, \Closure $onChunk, ?bool &$timedOut = null): int
{
    $timedOut = false;
    restoreStreamTimeout($stream);

    if (!inCoroutine() || streamNeverBlocks($stream)) {
        $chunk = \stream_get_contents($stream, $maxLength);
        if (false === $chunk || '' === $chunk) {
            return 0;
        }
        $onChunk($chunk);

        return \strlen($chunk);
    }

    $timeout = streamTimeout($stream);
    $total = withNonBlocking($stream, function () use ($stream, $maxLength, $onChunk, $timeout, &$timedOut) {
        $total = 0;
        $chunkSize = 65536;
        while (null === $maxLength || $total < $maxLength) {
            $want = null === $maxLength ? $chunkSize : \min($chunkSize, $maxLength - $total);
            $chunk = \fread($stream, $want);
            if (false === $chunk || '' === $chunk) {
                if (\feof($stream)) {
                    break; // genuine EOF
                }
                // Nothing yet, not EOF: only now does a real wait -- and cancellation -- happen.
                try {
                    \phasync::readable($stream, $timeout);
                } catch (\phasync\TimeoutException) {
                    $timedOut = true;
                    break;
                }

                continue; // something should be there now; try fread() again
            }
            $total += \strlen($chunk);
            $onChunk($chunk);
        }

        return $total;
    });

    if ($timedOut) {
        $chunk = nativeTimeoutProbe($stream, static fn () => \fread($stream, 65536));
        if (\is_string($chunk) && '' !== $chunk) {
            $onChunk($chunk);
            $total += \strlen($chunk);
        }
    }

    return $total;
}

/**
 * Writes the whole of `$data` to `$stream`, waiting for room whenever a chunk's `fwrite()`
 * accepts less than all of it. Outside a coroutine, or on a stream that never blocks
 * (`streamNeverBlocks()`), writes it all with one native call instead.
 *
 * Used by `fwrite()`/`fputs()` directly, and by the write half of `stream_copy_to_stream()`,
 * where a single `fwrite()` of a whole chunk (rule 3) may need several native calls to place
 * all of it. Each attempt is a plain, non-blocking `fwrite()` first: when the socket's send
 * buffer has room, that one call places everything (or whatever fits) immediately, exactly as
 * the native function would with room available, without ever checking phasync's own
 * cancellation (confirmed against a real app: a worker drain cancelling a coroutine mid-read,
 * whose own cleanup then writes a goodbye such as a WebSocket close frame to a socket that is
 * still writable, must reach the stream the same way a native `fwrite()` would -- no exception,
 * since the write never actually has to wait). Only when `fwrite()` returns `0` (the send
 * buffer is full right now: confirmed empirically distinct from `false`, which is a real
 * failure such as a broken pipe) does `phasync::writable()` wait for room -- confirmed
 * empirically that a *blocking* `fwrite()` does the same internally (filling a socket's send
 * buffer, then releasing it from another process, made a blocking `fwrite()` that originally
 * found no room succeed once room appeared, rather than returning a short write immediately the
 * way a non-blocking one does) -- and the same `fwrite()` is tried again once that wait returns.
 *
 * phasync's own per-wait timeout ({@see streamTimeout()}) applies fresh to each wait here, same
 * as {@see hookedLineRead()}'s read-side equivalent.
 *
 * On a timeout, returns `false` -- confirmed empirically to match the native function even when
 * some of `$data` had already been written in earlier iterations of the same call before the
 * timeout: a blocking `fwrite()` that fails to place everything within its configured timeout
 * reports the whole call as failed, not a partial count. The bytes already written did reach the
 * stream; only the *return value* folds that into `false`, matching native.
 *
 * @param resource $stream
 *
 * @return int|false the number of bytes written (`strlen($data)` unless the stream failed), or
 *                    `false` on a timeout
 */
function hookedWriteLoop(mixed $stream, string $data): int|false
{
    restoreStreamTimeout($stream);

    if (!inCoroutine() || streamNeverBlocks($stream)) {
        return \fwrite($stream, $data);
    }

    $timeout = streamTimeout($stream);
    $timedOut = false;
    $total = withNonBlocking($stream, function () use ($stream, $data, $timeout, &$timedOut) {
        $total = 0;
        $length = \strlen($data);
        while ($total < $length) {
            $written = \fwrite($stream, \substr($data, $total));
            if (false === $written) {
                break; // a real failure (e.g. a broken pipe): no amount of waiting fixes this
            }
            if (0 === $written) {
                // The send buffer is full right now, not a failure: only now does a real wait --
                // and cancellation -- happen.
                try {
                    \phasync::writable($stream, $timeout);
                } catch (\phasync\TimeoutException) {
                    $timedOut = true;

                    return $total;
                }

                continue; // there should be room now; try fwrite() again
            }
            $total += $written;
        }

        return $total;
    });

    if ($timedOut) {
        // The probe's own result is discarded: whatever it writes is a real side effect (the
        // bytes do go out), but the overall return value matches native's own "false, no matter
        // how much of $data already went through" timeout behaviour (see this function's
        // docblock), and still needs the probe for its 'timed_out' side effect.
        nativeTimeoutProbe($stream, static fn () => \fwrite($stream, \substr($data, $total)));

        return false;
    }

    return $total;
}
