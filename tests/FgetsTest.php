<?php

use function phasync\hooked\fgets as hooked_fgets;

function fgets_pair(): array
{
    return \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
}

test('outside a coroutine, matches the native function on a plain file', function () {
    $path = \tempnam(\sys_get_temp_dir(), 'phasync_hooked_');
    \file_put_contents($path, "hello\nworld\n");
    $f1 = \fopen($path, 'r');
    $f2 = \fopen($path, 'r');

    expect(hooked_fgets($f1))->toBe(\fgets($f2));
    expect(hooked_fgets($f1))->toBe(\fgets($f2));

    \fclose($f1);
    \fclose($f2);
    \unlink($path);
});

test('outside a coroutine, matches the native function on a socket, including the $length argument', function () {
    [$a, $junkA] = fgets_pair();
    [$b, $junkB] = fgets_pair();
    \fwrite($junkA, "hello\nworld\n");
    \fwrite($junkB, "hello\nworld\n");

    expect(hooked_fgets($a, 4))->toBe(\fgets($b, 4));
});

test('outside a coroutine, matches the native function at EOF', function () {
    $path = \tempnam(\sys_get_temp_dir(), 'phasync_hooked_');
    \file_put_contents($path, '');
    $f1 = \fopen($path, 'r');
    $f2 = \fopen($path, 'r');

    expect(hooked_fgets($f1))->toBe(\fgets($f2));
    expect(hooked_fgets($f1))->toBe(false);

    \fclose($f1);
    \fclose($f2);
    \unlink($path);
});

test('inside a coroutine, reads a line that is already available without waiting', function () {
    phasync::run(function () {
        [$a, $b] = fgets_pair();
        \fwrite($b, "hello world\n");

        $start = \microtime(true);
        $result = hooked_fgets($a);
        $elapsed = \microtime(true) - $start;

        expect($result)->toBe("hello world\n");
        expect($elapsed)->toBeLessThan(0.1);
    });
});

test('inside a coroutine, PHP\'s own read buffer is used without waiting for the socket', function () {
    phasync::run(function () {
        [$a, $b] = fgets_pair();
        \fwrite($b, "hello\nworld\n");
        // Prime PHP's internal read buffer with more than this fgets() will consume.
        \fread($a, 1);
        expect(\stream_get_meta_data($a)['unread_bytes'])->toBeGreaterThan(0);

        $result = hooked_fgets($a);

        expect($result)->toBe("ello\n");
    });
});

test('inside a coroutine, waits cooperatively for a line that has not arrived yet', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        [$a, $b] = fgets_pair();

        $reader = phasync::go(function () use ($a, &$log) {
            $log[] = 'read_start';
            $result = hooked_fgets($a);
            $log[] = 'read_end';

            return $result;
        });

        $progress = phasync::go(function () use (&$log) {
            $log[] = 'progress_start';
            phasync::sleep(0.01);
            $log[] = 'progress_end';
        });

        phasync::go(function () use ($b, &$log) {
            phasync::sleep(0.02);
            \fwrite($b, "hello world\n");
            $log[] = 'wrote';
        });

        $result = phasync::await($reader);
        phasync::await($progress);

        expect($result)->toBe("hello world\n");
    });

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('read_end', $log));
    expect(\array_search('wrote', $log))->toBeLessThan(\array_search('read_end', $log));
});

test('inside a coroutine, leaves the stream in blocking mode afterwards', function () {
    phasync::run(function () {
        [$a, $b] = fgets_pair();
        \fwrite($b, "x\n");
        hooked_fgets($a);
        expect(\stream_get_meta_data($a)['blocked'])->toBeTrue();
    });
});
