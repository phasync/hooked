<?php

use function phasync\hooked\pclose as hooked_pclose;
use function phasync\hooked\popen as hooked_popen;

test('outside a coroutine, matches the native function', function () {
    $hooked = hooked_popen('exit 7', 'r');
    $native = \popen('exit 7', 'r');

    expect(hooked_pclose($hooked))->toBe(\pclose($native));
});

test('closes the stream: it is no longer a valid resource afterwards', function () {
    $fp = hooked_popen('echo hello', 'r');
    hooked_pclose($fp);

    expect(\is_resource($fp))->toBeFalse();
});

test('inside a coroutine, returns the exit code once the process has already exited', function () {
    phasync::run(function () {
        $fp = hooked_popen('exit 3', 'r');
        \usleep(20_000); // give the (very fast) child a moment to actually exit

        $code = hooked_pclose($fp);

        expect($code)->toBe(3);
    });
});

test('inside a coroutine, waits cooperatively for a slow process to exit', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        $fp = hooked_popen('sleep 0.1; exit 9', 'r');

        $closer = phasync::go(function () use ($fp, &$log) {
            $log[] = 'close_start';
            $code = hooked_pclose($fp);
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

test('falls back to the native function for a handle not created by this package\'s popen()', function () {
    [$a, $b] = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
    [$c, $d] = \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);

    // Not a popen() handle at all (no entry in popenProcessTable()): matches whatever the
    // native function does with such a handle (confirmed empirically: no error, returns 0).
    expect(hooked_pclose($a))->toBe(\pclose($c));

    \fclose($b);
    \fclose($d);
});
