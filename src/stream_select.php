<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \stream_select()}.
 *
 * phasync's own waits (`readable()`/`writable()`) are each for one stream; this multiplexes
 * several by racing a coroutine per candidate stream (one per `$read` entry, one per `$write`
 * entry), waiting for the first to signal a shared flag, then cancelling the rest. Once anything
 * is ready, a native `stream_select()` with a zero timeout against the *original* `$read`,
 * `$write` and `$except` arrays reproduces the exact return value and the exact side effect
 * (rule 3): those arrays filtered down to the streams actually ready right now, including any
 * that became ready in the same instant as the one that woke this call.
 *
 * `$except` is not raced: phasync has no cooperative wait for an "exceptional condition" (out-of-
 * band data), so those streams are only ever checked at that final zero-timeout poll. An
 * exceptional condition that arises and clears entirely during the wait, without a watched
 * `$read`/`$write` stream also becoming ready at the same moment, is missed -- see the README's
 * "Deviations" section.
 *
 * With nothing in `$read` or `$write` to race (both empty or null; `$except` alone, or nothing at
 * all), there is nothing to wait on cooperatively, so the native function runs directly -- which,
 * with a `$seconds` timeout, blocks the process for it. Real code hits this only when
 * `stream_select()` is used as a timer with no streams, which does not occur in translated I/O
 * code; still a documented limitation.
 */
function stream_select(?array &$read, ?array &$write, ?array &$except, ?int $seconds, ?int $microseconds = null): int|false
{
    if (!inCoroutine()) {
        return \stream_select($read, $write, $except, $seconds, $microseconds);
    }

    $candidates = [];
    foreach ($read ?? [] as $stream) {
        $candidates[] = [$stream, false];
    }
    foreach ($write ?? [] as $stream) {
        $candidates[] = [$stream, true];
    }

    if ([] === $candidates) {
        return \stream_select($read, $write, $except, $seconds, $microseconds);
    }

    $timeout = null === $seconds ? \PHP_FLOAT_MAX : $seconds + ($microseconds ?? 0) / 1_000_000;

    $flag = new \stdClass();
    $fibers = [];
    foreach ($candidates as [$stream, $isWrite]) {
        $fibers[] = \phasync::go(static function () use ($stream, $isWrite, $flag): void {
            $isWrite ? \phasync::writable($stream) : \phasync::readable($stream);
            \phasync::raiseFlag($flag);
        });
    }

    \phasync::awaitFlag($flag, $timeout, false);

    foreach ($fibers as $fiber) {
        if (!$fiber->isTerminated()) {
            \phasync::cancel($fiber);
        }
    }
    foreach ($fibers as $fiber) {
        try {
            \phasync::await($fiber);
        } catch (\phasync\CancelledException) {
            // expected for whichever of the above this cancelled; any other exception (e.g. an
            // invalid stream) propagates, same as the native function failing outright would.
        }
    }

    // Whether awaitFlag() above returned because a stream is ready or because $timeout passed,
    // a native zero-timeout select against the *original* arrays produces the exact result and
    // the exact side effect either way: on a genuine timeout, nothing is ready right now either,
    // so this reproduces the native function's own "0, arrays cleared" timeout result, including
    // leaving a null array null (confirmed empirically -- only a non-null array is reset to []).
    return \stream_select($read, $write, $except, 0, 0);
}
