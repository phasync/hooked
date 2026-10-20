<?php

use function phasync\hooked\pcntl_wait as hooked_pcntl_wait;

/**
 * Forks a child that sleeps for a short time (to give an observer a chance to see it still
 * running) and then exits with the given code. Returns the child's pid.
 */
function pcntl_wait_fork_child(int $exitCode, int $sleepMicroseconds = 0): int
{
    $pid = \pcntl_fork();
    if (-1 === $pid) {
        throw new \RuntimeException('pcntl_fork() failed');
    }
    if (0 === $pid) {
        if ($sleepMicroseconds > 0) {
            \usleep($sleepMicroseconds);
        }
        exit($exitCode);
    }

    return $pid;
}

test('outside a coroutine, matches the native function', function () {
    $nativePid = pcntl_wait_fork_child(4);
    $nativeResult = \pcntl_wait($nativeStatus, 0, $nativeUsage);

    $hookedPid = pcntl_wait_fork_child(4);
    $hookedResult = hooked_pcntl_wait($hookedStatus, 0, $hookedUsage);

    expect($hookedResult)->toBe($hookedPid);
    expect($nativeResult)->toBe($nativePid);
    expect(\pcntl_wifexited($hookedStatus))->toBeTrue();
    expect(\pcntl_wexitstatus($hookedStatus))->toBe(4);
    expect(\pcntl_wifexited($nativeStatus))->toBeTrue();
    expect(\pcntl_wexitstatus($nativeStatus))->toBe(4);
});

test('outside a coroutine, WNOHANG returns 0 immediately while a child is still running', function () {
    $pid = pcntl_wait_fork_child(0, 50_000);
    $result = \pcntl_wait($status, \WNOHANG);

    expect($result)->toBe(0);

    // Reap it for real so it does not linger as a zombie.
    \pcntl_waitpid($pid, $status, 0);
});

test('inside a coroutine, with WNOHANG and a child still running, returns 0 immediately via the native function', function () {
    $pid = pcntl_wait_fork_child(0, 50_000);

    phasync::run(function () {
        $start = \microtime(true);
        $result = hooked_pcntl_wait($status, \WNOHANG);
        $elapsed = \microtime(true) - $start;

        expect($result)->toBe(0);
        expect($elapsed)->toBeLessThan(0.1);
    });

    // Reap it for real so it does not linger as a zombie.
    \pcntl_waitpid($pid, $status, 0);
});

test('inside a coroutine, waits cooperatively for a slow child to exit while another coroutine makes progress', function () {
    $log = [];
    $pid = pcntl_wait_fork_child(7, 50_000);

    phasync::run(function () use (&$log, $pid) {
        $waiter = phasync::go(function () use (&$log) {
            $log[] = 'wait_start';
            $result = hooked_pcntl_wait($status, 0, $usage);
            $log[] = 'wait_end';

            return [$result, $status];
        });

        $progress = phasync::go(function () use (&$log) {
            $log[] = 'progress_start';
            phasync::sleep(0.01);
            $log[] = 'progress_end';
        });

        [$result, $status] = phasync::await($waiter);
        phasync::await($progress);

        expect($result)->toBe($pid);
        expect(\pcntl_wifexited($status))->toBeTrue();
        expect(\pcntl_wexitstatus($status))->toBe(7);
    });

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('wait_end', $log));
});
