<?php

use function phasync\hooked\time_sleep_until as hooked_time_sleep_until;

test('outside a coroutine, matches the native function', function () {
    $target = \microtime(true) + 0.02;
    expect(hooked_time_sleep_until($target))->toBe(true);
    expect(\microtime(true))->toBeGreaterThanOrEqual($target);
});

test('outside a coroutine, a timestamp in the past warns and returns false like the native function', function () {
    $target = \microtime(true) - 1;

    $nativeWarning = null;
    \set_error_handler(function (int $errno, string $message) use (&$nativeWarning) {
        $nativeWarning = $message;

        return true;
    });
    $nativeResult = \time_sleep_until($target);
    \restore_error_handler();

    $hookedWarning = null;
    \set_error_handler(function (int $errno, string $message) use (&$hookedWarning) {
        $hookedWarning = $message;

        return true;
    });
    $hookedResult = hooked_time_sleep_until($target);
    \restore_error_handler();

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedResult)->toBe(false);
    expect($hookedWarning)->toBe($nativeWarning);
});

test('inside a coroutine, sleeps until the timestamp and returns true', function () {
    phasync::run(function () {
        $target = \microtime(true) + 0.02;
        $result = hooked_time_sleep_until($target);

        expect($result)->toBe(true);
        expect(\microtime(true))->toBeGreaterThanOrEqual($target);
    });
});

test('inside a coroutine, two sleepers interleave: the shorter one finishes first', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        phasync::go(function () use (&$log) {
            $log[] = 'a_start';
            hooked_time_sleep_until(\microtime(true) + 0.1);
            $log[] = 'a_end';
        });
        phasync::go(function () use (&$log) {
            $log[] = 'b_start';
            hooked_time_sleep_until(\microtime(true) + 0.02);
            $log[] = 'b_end';
        });
    });

    expect($log)->toBe(['a_start', 'b_start', 'b_end', 'a_end']);
});
