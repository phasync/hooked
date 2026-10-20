<?php

use function phasync\hooked\fgetc as hooked_fgetc;

function fgetc_pair(): array
{
    return \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
}

test('outside a coroutine, matches the native function on a plain file', function () {
    $path = \tempnam(\sys_get_temp_dir(), 'phasync_hooked_');
    \file_put_contents($path, 'hi');
    $f1 = \fopen($path, 'r');
    $f2 = \fopen($path, 'r');

    expect(hooked_fgetc($f1))->toBe(\fgetc($f2));
    expect(hooked_fgetc($f1))->toBe(\fgetc($f2));

    \fclose($f1);
    \fclose($f2);
    \unlink($path);
});

test('outside a coroutine, matches the native function on a socket', function () {
    [$a, $junkA] = fgetc_pair();
    [$b, $junkB] = fgetc_pair();
    \fwrite($junkA, 'hi');
    \fwrite($junkB, 'hi');

    expect(hooked_fgetc($a))->toBe(\fgetc($b));
});

test('outside a coroutine, matches the native function at EOF', function () {
    $path = \tempnam(\sys_get_temp_dir(), 'phasync_hooked_');
    \file_put_contents($path, '');
    $f1 = \fopen($path, 'r');
    $f2 = \fopen($path, 'r');

    expect(hooked_fgetc($f1))->toBe(\fgetc($f2));
    expect(hooked_fgetc($f1))->toBe(false);

    \fclose($f1);
    \fclose($f2);
    \unlink($path);
});

test('inside a coroutine, reads a byte that is already available without waiting', function () {
    phasync::run(function () {
        [$a, $b] = fgetc_pair();
        \fwrite($b, 'hello');

        $start = \microtime(true);
        $result = hooked_fgetc($a);
        $elapsed = \microtime(true) - $start;

        expect($result)->toBe('h');
        expect($elapsed)->toBeLessThan(0.1);
    });
});

test('inside a coroutine, PHP\'s own read buffer is used without waiting for the socket', function () {
    phasync::run(function () {
        [$a, $b] = fgetc_pair();
        \fwrite($b, 'hello');
        // Prime PHP's internal read buffer with more than this fgetc() will consume.
        \fread($a, 2);
        expect(\stream_get_meta_data($a)['unread_bytes'])->toBeGreaterThan(0);

        $result = hooked_fgetc($a);

        expect($result)->toBe('l');
    });
});

test('inside a coroutine, waits cooperatively for a byte that has not arrived yet', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        [$a, $b] = fgetc_pair();

        $reader = phasync::go(function () use ($a, &$log) {
            $log[] = 'read_start';
            $result = hooked_fgetc($a);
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
            \fwrite($b, 'x');
            $log[] = 'wrote';
        });

        $result = phasync::await($reader);
        phasync::await($progress);

        expect($result)->toBe('x');
    });

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('read_end', $log));
    expect(\array_search('wrote', $log))->toBeLessThan(\array_search('read_end', $log));
});

test('inside a coroutine, leaves the stream in blocking mode afterwards', function () {
    phasync::run(function () {
        [$a, $b] = fgetc_pair();
        \fwrite($b, 'x');
        hooked_fgetc($a);
        expect(\stream_get_meta_data($a)['blocked'])->toBeTrue();
    });
});

test('inside a coroutine, a configured timeout is honoured and matches the native function exactly', function () {
    [$nativeStream, $nativeStreamPeer] = fgetc_pair();
    \stream_set_timeout($nativeStream, 0, 100_000);
    $nativeResult = \fgetc($nativeStream);
    $nativeTimedOut = \stream_get_meta_data($nativeStream)['timed_out'];

    $hookedResult = null;
    $hookedTimedOut = null;
    phasync::run(function () use (&$hookedResult, &$hookedTimedOut) {
        [$a, $aPeer] = fgetc_pair();
        \phasync\hooked\stream_set_timeout($a, 0, 100_000);
        $hookedResult = hooked_fgetc($a);
        $hookedTimedOut = \stream_get_meta_data($a)['timed_out'];
    });

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedResult)->toBe(false);
    expect($hookedTimedOut)->toBe($nativeTimedOut);
    expect($hookedTimedOut)->toBeTrue();
});
