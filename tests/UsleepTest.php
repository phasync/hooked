<?php

use function phasync\hooked\usleep as hooked_usleep;

test('outside a coroutine, matches the native function', function () {
    $start = \microtime(true);
    $result = hooked_usleep(1000);
    $elapsed = \microtime(true) - $start;

    expect($result)->toBeNull(); // usleep() returns void
    expect($elapsed)->toBeGreaterThanOrEqual(0.0);
    expect($elapsed)->toBeLessThan(0.2);
});

test('outside a coroutine, rejects a negative argument like the native function', function () {
    $native = null;
    $hooked = null;
    try {
        \usleep(-1);
    } catch (\ValueError $e) {
        $native = $e->getMessage();
    }
    try {
        hooked_usleep(-1);
    } catch (\ValueError $e) {
        $hooked = $e->getMessage();
    }
    expect($hooked)->not->toBeNull();
    expect($hooked)->toBe($native);
});

test('inside a coroutine, sleeps roughly the requested duration', function () {
    phasync::run(function () {
        $start = \microtime(true);
        hooked_usleep(20_000); // 20ms
        $elapsed = \microtime(true) - $start;

        expect($elapsed)->toBeGreaterThanOrEqual(0.015);
        expect($elapsed)->toBeLessThan(0.2);
    });
});

test('inside a coroutine, two sleepers interleave: the shorter one finishes first', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        phasync::go(function () use (&$log) {
            $log[] = 'a_start';
            hooked_usleep(100_000);
            $log[] = 'a_end';
        });
        phasync::go(function () use (&$log) {
            $log[] = 'b_start';
            hooked_usleep(20_000);
            $log[] = 'b_end';
        });
    });

    expect($log)->toBe(['a_start', 'b_start', 'b_end', 'a_end']);
});
