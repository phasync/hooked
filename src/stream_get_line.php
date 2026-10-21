<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \stream_get_line()}.
 *
 * Accumulates `$stream` one byte at a time (waiting for readability in between, when PHP's own
 * buffer is empty) until the accumulated bytes end with `$ending`, `$length` is reached, or EOF
 * -- then strips `$ending` off, matching the native function (confirmed empirically it strips
 * it; `fgets()` by contrast keeps its `"\n"`).
 *
 * Not built on native `stream_get_line()` calls the way {@see \phasync\hooked\fgets()} is built
 * on native `fgets()` calls: confirmed empirically that a *non-blocking* `stream_get_line()`
 * that cannot yet satisfy `$ending`/`$length` from what is currently available returns `false`
 * *without draining anything from the socket* -- so the stream stays reported "readable" by
 * phasync's poller for the exact same still-unconsumed bytes on every subsequent wait, which
 * never actually waits again (it is still "ready"), which never progresses: a tight loop that
 * does not time out and does not make progress. A *blocking* `stream_get_line()` does not hit
 * this because it drains what is available into its own internal state before waiting for more
 * (confirmed empirically: `unread_bytes` changes after a blocking call that times out, unlike a
 * non-blocking one, which leaves it untouched) -- behaviour this package cannot reproduce by
 * calling the non-blocking native function repeatedly. Reading a single byte at a time avoids
 * the asymmetry entirely (each native `fread($stream, 1)` either returns a real byte or nothing,
 * never "some but not enough"), at the cost of one native call per byte -- accepted, since lines
 * read this way are short in practice. Each byte is tried first (rule 3): only when `fread()`
 * returns `''` and `\feof($stream)` is still false does this wait for readability, then try
 * again.
 *
 * `stream_get_line()`'s own `$length` allows `$length` bytes outright, unlike `fgets()`'s
 * `$length - 1` (confirmed empirically to differ, and irrelevant here anyway since this counts
 * raw bytes itself rather than delegating to native's own convention); `0` means no cap at all
 * (also confirmed), and a negative `$length` is not something to wait for -- the native function
 * throws a `ValueError`, so it is called directly to reproduce that exactly. An empty `$ending`
 * means there is no delimiter to look for: reading stops only at `$length` or EOF, same as
 * native.
 */
function stream_get_line(mixed $stream, int $length, string $ending = ''): string|false
{
    restoreStreamTimeout($stream);

    if ($length < 0 || !inCoroutine() || streamNeverBlocks($stream)) {
        return \stream_get_line($stream, $length, $ending);
    }

    $maxBytes = 0 === $length ? null : $length;
    $endingLength = \strlen($ending);
    $timeout = streamTimeout($stream);
    $buffer = '';
    $timedOut = false;

    withNonBlocking($stream, function () use ($stream, $maxBytes, $ending, $endingLength, $timeout, &$buffer, &$timedOut) {
        while (null === $maxBytes || \strlen($buffer) < $maxBytes) {
            $byte = \fread($stream, 1);
            if (false === $byte || '' === $byte) {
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

                continue; // a byte should be there now; try fread() again
            }
            $buffer .= $byte;
            if ($endingLength > 0 && \str_ends_with($buffer, $ending)) {
                $buffer = \substr($buffer, 0, -$endingLength);

                return;
            }
        }
    });

    if ($timedOut) {
        // Confirmed empirically: unlike fgets() (which returns its partial line on a timeout),
        // a timed-out stream_get_line() returns false outright, discarding whatever had
        // accumulated -- the native function only returns a partial result at genuine EOF, not
        // on a timeout. The probe's own result is discarded; it is still needed for its
        // 'timed_out' side effect.
        nativeTimeoutProbe($stream, static fn () => \fread($stream, 1));

        return false;
    }

    return '' === $buffer ? false : $buffer;
}
