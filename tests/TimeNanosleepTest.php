<?php

use function phasync\hooked\time_nanosleep as hooked_time_nanosleep;

test('outside a coroutine, matches the native function', function () {
    expect(hooked_time_nanosleep(0, 1_000_000))->toBe(true);
});

test('outside a coroutine, rejects invalid arguments like the native function', function (int $seconds, int $nanoseconds) {
    $native = null;
    $hooked = null;
    try {
        \time_nanosleep($seconds, $nanoseconds);
    } catch (\ValueError $e) {
        $native = $e->getMessage();
    }
    try {
        hooked_time_nanosleep($seconds, $nanoseconds);
    } catch (\ValueError $e) {
        $hooked = $e->getMessage();
    }
    expect($hooked)->not->toBeNull();
    expect($hooked)->toBe($native);
})->with([
    'negative seconds' => [-1, 0],
    'negative nanoseconds' => [0, -1],
    'nanoseconds out of range' => [0, 1_000_000_000],
]);

test('inside a coroutine, invalid arguments still throw (delegated to the native function)', function () {
    phasync::run(function () {
        expect(fn () => hooked_time_nanosleep(-1, 0))->toThrow(\ValueError::class);
    });
});

test('inside a coroutine, sleeps roughly the requested duration and returns true', function () {
    phasync::run(function () {
        $start = \microtime(true);
        $result = hooked_time_nanosleep(0, 20_000_000); // 20ms
        $elapsed = \microtime(true) - $start;

        expect($result)->toBe(true);
        expect($elapsed)->toBeGreaterThanOrEqual(0.015);
        expect($elapsed)->toBeLessThan(0.2);
    });
});

test('inside a coroutine, two sleepers interleave: the shorter one finishes first', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        phasync::go(function () use (&$log) {
            $log[] = 'a_start';
            hooked_time_nanosleep(0, 100_000_000);
            $log[] = 'a_end';
        });
        phasync::go(function () use (&$log) {
            $log[] = 'b_start';
            hooked_time_nanosleep(0, 20_000_000);
            $log[] = 'b_end';
        });
    });

    expect($log)->toBe(['a_start', 'b_start', 'b_end', 'a_end']);
});
