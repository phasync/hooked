<?php

use function phasync\hooked\sleep as hooked_sleep;

test('outside a coroutine, matches the native function', function () {
    $start = \microtime(true);
    expect(hooked_sleep(0))->toBe(\sleep(0));
    expect(\microtime(true) - $start)->toBeLessThan(0.2);
});

test('outside a coroutine, rejects a negative argument like the native function', function () {
    $native = null;
    $hooked = null;
    try {
        \sleep(-1);
    } catch (\ValueError $e) {
        $native = $e->getMessage();
    }
    try {
        hooked_sleep(-1);
    } catch (\ValueError $e) {
        $hooked = $e->getMessage();
    }
    expect($hooked)->not->toBeNull();
    expect($hooked)->toBe($native);
});

test('inside a coroutine, sleeps roughly the requested duration and returns 0', function () {
    phasync::run(function () {
        $start = \microtime(true);
        $result = hooked_sleep(0);
        $elapsed = \microtime(true) - $start;

        expect($result)->toBe(0);
        expect($elapsed)->toBeLessThan(0.1);
    });
});

test('inside a coroutine, sleep(0) yields to the ready queue instead of running straight through', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        phasync::go(function () use (&$log) {
            $log[] = 'other_start';
            phasync::yield(); // the afterNext queue: lower priority than sleep(0)'s ready queue
            $log[] = 'other_end';
        });
        $log[] = 'before_sleep';
        hooked_sleep(0); // enqueues this coroutine; it is the only one in the ready queue
        $log[] = 'after_sleep';
    });

    expect($log)->toBe(['other_start', 'before_sleep', 'after_sleep', 'other_end']);
});

test('inside a coroutine, two sleepers interleave: the shorter one finishes first', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        phasync::go(function () use (&$log) {
            $log[] = 'a_start';
            hooked_sleep(1);
            $log[] = 'a_end';
        });
        phasync::go(function () use (&$log) {
            $log[] = 'b_start';
            \phasync::sleep(0.05); // a fraction of a second, via phasync directly (sleep() only takes whole seconds)
            $log[] = 'b_end';
        });
    });

    expect($log)->toBe(['a_start', 'b_start', 'b_end', 'a_end']);
});
