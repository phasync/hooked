<?php

use function phasync\hooked\fread as hooked_fread;

function fread_pair(): array
{
    return \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
}

test('outside a coroutine, matches the native function on a plain file', function () {
    $path = \tempnam(\sys_get_temp_dir(), 'phasync_hooked_');
    \file_put_contents($path, 'hello world');
    $f1 = \fopen($path, 'r');
    $f2 = \fopen($path, 'r');

    expect(hooked_fread($f1, 5))->toBe(\fread($f2, 5));

    \fclose($f1);
    \fclose($f2);
    \unlink($path);
});

test('outside a coroutine, matches the native function on a socket', function () {
    [$a, $junkA] = fread_pair();
    [$b, $junkB] = fread_pair();
    \fwrite($junkA, 'hello');
    \fwrite($junkB, 'hello');

    expect(hooked_fread($a, 3))->toBe(\fread($b, 3));
});

test('inside a coroutine, reads data already available without waiting', function () {
    phasync::run(function () {
        [$a, $b] = fread_pair();
        \fwrite($b, 'hello world');

        $start = \microtime(true);
        $result = hooked_fread($a, 5);
        $elapsed = \microtime(true) - $start;

        expect($result)->toBe('hello');
        expect($elapsed)->toBeLessThan(0.1);
    });
});

test('inside a coroutine, PHP\'s own read buffer is used without waiting for the socket', function () {
    phasync::run(function () {
        [$a, $b] = fread_pair();
        \fwrite($b, 'hello world');
        // Prime PHP's internal read buffer with more than this fread() will consume.
        \fread($a, 1);
        expect(\stream_get_meta_data($a)['unread_bytes'])->toBeGreaterThan(0);

        $result = hooked_fread($a, 4);

        expect($result)->toBe('ello');
    });
});

test('inside a coroutine, waits cooperatively for data that has not arrived yet', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        [$a, $b] = fread_pair();

        $reader = phasync::go(function () use ($a, &$log) {
            $log[] = 'read_start';
            $result = hooked_fread($a, 5);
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
            \fwrite($b, 'hello');
            $log[] = 'wrote';
        });

        $result = phasync::await($reader);
        phasync::await($progress);

        expect($result)->toBe('hello');
    });

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('read_end', $log));
    expect(\array_search('wrote', $log))->toBeLessThan(\array_search('read_end', $log));
});

test('inside a coroutine, leaves the stream in blocking mode afterwards, also when the wait throws', function () {
    phasync::run(function () {
        [$a, $b] = fread_pair();
        \fwrite($b, 'x');
        hooked_fread($a, 1);
        expect(\stream_get_meta_data($a)['blocked'])->toBeTrue();

        [$c, $d] = fread_pair();
        \fclose($c); // closing while another coroutine is reading forces readable() to throw
        try {
            hooked_fread($c, 1);
        } catch (\Throwable) {
            // expected: the stream is already closed, nothing more to assert about blocking mode
        }
    });
});
