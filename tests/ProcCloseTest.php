<?php

use function phasync\hooked\proc_close as hooked_proc_close;

function proc_close_spec(): array
{
    return [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
}

test('outside a coroutine, matches the native function', function () {
    $proc1 = \proc_open('exit 7', proc_close_spec(), $pipes1);
    \fclose($pipes1[0]);
    \fclose($pipes1[1]);
    \fclose($pipes1[2]);

    $proc2 = \proc_open('exit 7', proc_close_spec(), $pipes2);
    \fclose($pipes2[0]);
    \fclose($pipes2[1]);
    \fclose($pipes2[2]);

    $hookedResult = hooked_proc_close($proc1);
    $nativeResult = \proc_close($proc2);

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedResult)->toBe(7);
});

test('inside a coroutine, returns the exit code once the process has already exited', function () {
    phasync::run(function () {
        $proc = \proc_open('exit 3', proc_close_spec(), $pipes);
        \fclose($pipes[0]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);

        // Give the (very fast) child a moment to actually exit before polling.
        \usleep(20_000);

        $code = hooked_proc_close($proc);

        expect($code)->toBe(3);
    });
});

test('inside a coroutine, waits cooperatively for a slow process to exit', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        $proc = \proc_open('sleep 0.1; exit 9', proc_close_spec(), $pipes);
        \fclose($pipes[0]);
        \fclose($pipes[1]);
        \fclose($pipes[2]);

        $closer = phasync::go(function () use ($proc, &$log) {
            $log[] = 'close_start';
            $code = hooked_proc_close($proc);
            $log[] = 'close_end';

            return $code;
        });

        $progress = phasync::go(function () use (&$log) {
            $log[] = 'progress_start';
            phasync::sleep(0.01);
            $log[] = 'progress_end';
        });

        $code = phasync::await($closer);
        phasync::await($progress);

        expect($code)->toBe(9);
    });

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('close_end', $log));
});
