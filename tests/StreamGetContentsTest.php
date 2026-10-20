<?php

use function phasync\hooked\stream_get_contents as hooked_stream_get_contents;

function sgc_pair(): array
{
    return \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
}

test('outside a coroutine, matches the native function on a plain file', function () {
    $path = \tempnam(\sys_get_temp_dir(), 'phasync_hooked_');
    \file_put_contents($path, 'hello world');
    $f1 = \fopen($path, 'r');
    $f2 = \fopen($path, 'r');

    expect(hooked_stream_get_contents($f1))->toBe(\stream_get_contents($f2));

    \fclose($f1);
    \fclose($f2);
    \unlink($path);
});

test('outside a coroutine, matches the native function with a length and an offset', function () {
    [$a, $junk] = sgc_pair();
    [$b, $junk2] = sgc_pair();
    \fwrite($junk, '0123456789');
    \fwrite($junk2, '0123456789');

    expect(hooked_stream_get_contents($a, 4, 3))->toBe(\stream_get_contents($b, 4, 3));
});

test('inside a coroutine, reads what is already available without waiting', function () {
    phasync::run(function () {
        [$a, $b] = sgc_pair();
        \fwrite($b, 'hello world');
        \fclose($b); // EOF

        $start = \microtime(true);
        $result = hooked_stream_get_contents($a);
        $elapsed = \microtime(true) - $start;

        expect($result)->toBe('hello world');
        expect($elapsed)->toBeLessThan(0.1);
    });
});

test('inside a coroutine, a length and an offset behave like the native function', function () {
    phasync::run(function () {
        [$a, $b] = sgc_pair();
        \fwrite($b, '0123456789');
        \fclose($b);

        expect(hooked_stream_get_contents($a, 4, 3))->toBe('3456');
    });
});

test('inside a coroutine, reads data that is still arriving: waits across several writes', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        [$a, $b] = sgc_pair();

        $reader = phasync::go(function () use ($a, &$log) {
            $log[] = 'read_start';
            $content = hooked_stream_get_contents($a);
            $log[] = 'read_end';

            return $content;
        });

        phasync::go(function () use ($b, &$log) {
            \fwrite($b, 'first-');
            $log[] = 'wrote_first';
            phasync::sleep(0.02);
            \fwrite($b, 'second');
            $log[] = 'wrote_second';
            \fclose($b);
        });

        $progress = phasync::go(function () use (&$log) {
            $log[] = 'progress_start';
            phasync::sleep(0.01);
            $log[] = 'progress_end';
        });

        $content = phasync::await($reader);
        phasync::await($progress);

        expect($content)->toBe('first-second');
    });

    // The reader waited (did not busy-block): progress ran to completion while it waited.
    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('read_end', $log));
    expect(\array_search('wrote_second', $log))->toBeLessThan(\array_search('read_end', $log));
});

test('inside a coroutine, leaves the stream in blocking mode afterwards', function () {
    phasync::run(function () {
        [$a, $b] = sgc_pair();
        \fwrite($b, 'x');
        \fclose($b);

        hooked_stream_get_contents($a);

        expect(\stream_get_meta_data($a)['blocked'])->toBeTrue();
    });
});

test('inside a coroutine, a configured timeout is honoured and matches the native function exactly', function () {
    // Confirmed empirically: a timed-out stream_get_contents() returns its partial content,
    // not false (unlike stream_get_line()'s own, different, timeout behaviour).
    [$nativeStream, $nativeStreamPeer] = sgc_pair();
    \fwrite($nativeStreamPeer, 'partial-no-eof-yet');
    \stream_set_timeout($nativeStream, 0, 150_000);
    $nativeResult = \stream_get_contents($nativeStream);
    $nativeTimedOut = \stream_get_meta_data($nativeStream)['timed_out'];

    $hookedResult = null;
    $hookedTimedOut = null;
    phasync::run(function () use (&$hookedResult, &$hookedTimedOut) {
        [$a, $aPeer] = sgc_pair();
        \fwrite($aPeer, 'partial-no-eof-yet');
        \phasync\hooked\stream_set_timeout($a, 0, 150_000);
        $hookedResult = hooked_stream_get_contents($a);
        $hookedTimedOut = \stream_get_meta_data($a)['timed_out'];
    });

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedResult)->toBe('partial-no-eof-yet');
    expect($hookedTimedOut)->toBe($nativeTimedOut);
    expect($hookedTimedOut)->toBeTrue();
});
