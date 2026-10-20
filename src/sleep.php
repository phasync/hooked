<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \sleep()}.
 *
 * Outside a coroutine, calls the native function. Inside one, waits with {@see \phasync::sleep()}
 * so other coroutines run meanwhile, then returns 0 the way `sleep()` does when it was not
 * interrupted by a signal (phasync's wait is never interrupted that way).
 */
function sleep(int $seconds): int
{
    if (!inCoroutine() || $seconds < 0) {
        return \sleep($seconds);
    }
    \phasync::sleep($seconds);

    return 0;
}

/**
 * Cooperative replacement for {@see \usleep()}.
 */
function usleep(int $microseconds): void
{
    if (!inCoroutine() || $microseconds < 0) {
        \usleep($microseconds);

        return;
    }
    \phasync::sleep($microseconds / 1_000_000);
}

/**
 * Cooperative replacement for {@see \time_nanosleep()}.
 *
 * Invalid arguments are not something to wait for: the native function is called directly so
 * its ValueError (one of three, depending on which argument and how) is reproduced exactly.
 */
function time_nanosleep(int $seconds, int $nanoseconds): bool|array
{
    if (!inCoroutine() || $seconds < 0 || $nanoseconds < 0 || $nanoseconds >= 1_000_000_000) {
        return \time_nanosleep($seconds, $nanoseconds);
    }
    \phasync::sleep($seconds + $nanoseconds / 1_000_000_000);

    return true;
}

/**
 * Cooperative replacement for {@see \time_sleep_until()}.
 *
 * A `$timestamp` in the past is not something to wait for: the native function is called
 * directly so its warning and `false` return are reproduced exactly.
 */
function time_sleep_until(float $timestamp): bool
{
    $delay = $timestamp - \microtime(true);
    if (!inCoroutine() || $delay <= 0) {
        return \time_sleep_until($timestamp);
    }
    \phasync::sleep($delay);

    return true;
}
