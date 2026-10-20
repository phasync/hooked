<?php

use function phasync\hooked\flock as hooked_flock;

function flock_test_file(): string
{
    return \tempnam(\sys_get_temp_dir(), 'phasync_hooked_flock_');
}

test('outside a coroutine, an uncontended lock matches the native function', function () {
    $path = flock_test_file();
    $f1 = \fopen($path, 'c');
    $f2 = \fopen($path, 'c');

    $nativeResult = \flock($f1, \LOCK_EX, $nativeWouldBlock);
    \flock($f1, \LOCK_UN);

    $hookedResult = hooked_flock($f2, \LOCK_EX, $hookedWouldBlock);
    \flock($f2, \LOCK_UN);

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedWouldBlock)->toBe($nativeWouldBlock);

    \fclose($f1);
    \fclose($f2);
    \unlink($path);
});

test('outside a coroutine, a non-blocking request on an already-locked file matches the native function', function () {
    $path = flock_test_file();
    $holder = \fopen($path, 'c');
    \flock($holder, \LOCK_EX);

    $f1 = \fopen($path, 'c');
    $f2 = \fopen($path, 'c');

    $nativeResult = \flock($f1, \LOCK_EX | \LOCK_NB, $nativeWouldBlock);
    $hookedResult = hooked_flock($f2, \LOCK_EX | \LOCK_NB, $hookedWouldBlock);

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedResult)->toBe(false);
    expect($hookedWouldBlock)->toBe($nativeWouldBlock);
    expect($hookedWouldBlock)->toBe(1);

    \fclose($holder);
    \fclose($f1);
    \fclose($f2);
    \unlink($path);
});

test('inside a coroutine, an uncontended lock succeeds immediately', function () {
    $path = flock_test_file();
    phasync::run(function () use ($path) {
        $f = \fopen($path, 'c');
        $start = \microtime(true);
        $result = hooked_flock($f, \LOCK_EX, $wouldBlock);
        $elapsed = \microtime(true) - $start;

        expect($result)->toBe(true);
        expect($wouldBlock)->toBe(0);
        expect($elapsed)->toBeLessThan(0.1);

        \flock($f, \LOCK_UN);
        \fclose($f);
    });
    \unlink($path);
});

test('inside a coroutine, a blocking request waits cooperatively for a lock held by another coroutine', function () {
    $path = flock_test_file();
    $log = [];

    phasync::run(function () use ($path, &$log) {
        $holderHandle = \fopen($path, 'c');
        $waiterHandle = \fopen($path, 'c');

        $holder = phasync::go(function () use ($holderHandle, &$log) {
            hooked_flock($holderHandle, \LOCK_EX);
            $log[] = 'holder_acquired';
            phasync::sleep(0.05);
            $log[] = 'holder_release';
            \flock($holderHandle, \LOCK_UN);
        });

        phasync::sleep(0.01); // let the holder acquire the lock first

        $waiter = phasync::go(function () use ($waiterHandle, &$log) {
            $log[] = 'waiter_start';
            hooked_flock($waiterHandle, \LOCK_EX);
            $log[] = 'waiter_acquired';
            \flock($waiterHandle, \LOCK_UN);
        });

        $progress = phasync::go(function () use (&$log) {
            $log[] = 'progress_start';
            phasync::sleep(0.01);
            $log[] = 'progress_end';
        });

        phasync::await($holder);
        phasync::await($waiter);
        phasync::await($progress);

        \fclose($holderHandle);
        \fclose($waiterHandle);
    });
    \unlink($path);

    expect($log)->toBe([
        'holder_acquired',
        'waiter_start',
        'progress_start',
        'progress_end',
        'holder_release',
        'waiter_acquired',
    ]);
});
