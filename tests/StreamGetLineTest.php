<?php

use function phasync\hooked\stream_get_line as hooked_stream_get_line;

function stream_get_line_pair(): array
{
    return \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
}

test('outside a coroutine, matches the native function on a plain file', function () {
    $path = \tempnam(\sys_get_temp_dir(), 'phasync_hooked_');
    \file_put_contents($path, "hello\nworld\n");
    $f1 = \fopen($path, 'r');
    $f2 = \fopen($path, 'r');

    expect(hooked_stream_get_line($f1, 1024, "\n"))->toBe(\stream_get_line($f2, 1024, "\n"));
    expect(hooked_stream_get_line($f1, 1024, "\n"))->toBe(\stream_get_line($f2, 1024, "\n"));

    \fclose($f1);
    \fclose($f2);
    \unlink($path);
});

test('outside a coroutine, matches the native function on a socket, including the $length cap', function () {
    [$a, $junkA] = stream_get_line_pair();
    [$b, $junkB] = stream_get_line_pair();
    \fwrite($junkA, "hello\nworld\n");
    \fwrite($junkB, "hello\nworld\n");

    expect(hooked_stream_get_line($a, 3, "\n"))->toBe(\stream_get_line($b, 3, "\n"));
});

test('outside a coroutine, matches the native function at EOF', function () {
    $path = \tempnam(\sys_get_temp_dir(), 'phasync_hooked_');
    \file_put_contents($path, '');
    $f1 = \fopen($path, 'r');
    $f2 = \fopen($path, 'r');

    expect(hooked_stream_get_line($f1, 1024, "\n"))->toBe(\stream_get_line($f2, 1024, "\n"));
    expect(hooked_stream_get_line($f1, 1024, "\n"))->toBe(false);

    \fclose($f1);
    \fclose($f2);
    \unlink($path);
});

test('inside a coroutine, reads up to the ending when it is already available without waiting', function () {
    phasync::run(function () {
        [$a, $b] = stream_get_line_pair();
        \fwrite($b, 'hello world|');

        $start = \microtime(true);
        $result = hooked_stream_get_line($a, 1024, '|');
        $elapsed = \microtime(true) - $start;

        expect($result)->toBe('hello world');
        expect($elapsed)->toBeLessThan(0.1);
    });
});

test('inside a coroutine, PHP\'s own read buffer is used without waiting for the socket', function () {
    phasync::run(function () {
        [$a, $b] = stream_get_line_pair();
        \fwrite($b, "hello\nworld\n");
        // Prime PHP's internal read buffer with more than this call will consume.
        \fread($a, 1);
        expect(\stream_get_meta_data($a)['unread_bytes'])->toBeGreaterThan(0);

        $result = hooked_stream_get_line($a, 1024, "\n");

        expect($result)->toBe('ello');
    });
});

test('inside a coroutine, waits cooperatively for the ending that has not arrived yet', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        [$a, $b] = stream_get_line_pair();

        $reader = phasync::go(function () use ($a, &$log) {
            $log[] = 'read_start';
            $result = hooked_stream_get_line($a, 1024, '|');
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
            \fwrite($b, 'hello world|');
            $log[] = 'wrote';
        });

        $result = phasync::await($reader);
        phasync::await($progress);

        expect($result)->toBe('hello world');
    });

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('read_end', $log));
    expect(\array_search('wrote', $log))->toBeLessThan(\array_search('read_end', $log));
});

test('inside a coroutine, leaves the stream in blocking mode afterwards', function () {
    phasync::run(function () {
        [$a, $b] = stream_get_line_pair();
        \fwrite($b, "x\n");
        hooked_stream_get_line($a, 1024, "\n");
        expect(\stream_get_meta_data($a)['blocked'])->toBeTrue();
    });
});
