<?php

use function phasync\hooked\stream_select as hooked_stream_select;

function ss_pair(): array
{
    return \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
}

test('outside a coroutine, matches the native function when something is already ready', function () {
    [$a, $b] = ss_pair();
    \fwrite($b, 'x');
    [$c, $d] = ss_pair();
    \fwrite($d, 'x');

    $read1 = [$a];
    $write1 = null;
    $except1 = null;
    $hookedResult = hooked_stream_select($read1, $write1, $except1, 1);

    $read2 = [$c];
    $write2 = null;
    $except2 = null;
    $nativeResult = \stream_select($read2, $write2, $except2, 1);

    expect($hookedResult)->toBe($nativeResult);
    expect($read1)->toBe([$a]);
    expect($read2)->toBe([$c]);
});

test('outside a coroutine, a timeout matches the native function', function () {
    [$a, $b] = ss_pair();
    [$c, $d] = ss_pair();

    $read1 = [$a];
    $write1 = null;
    $except1 = null;
    $hookedResult = hooked_stream_select($read1, $write1, $except1, 0, 10_000);

    $read2 = [$c];
    $write2 = null;
    $except2 = null;
    $nativeResult = \stream_select($read2, $write2, $except2, 0, 10_000);

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedResult)->toBe(0);
    expect($read1)->toBe([]);
    expect($write1)->toBeNull();
    expect($except1)->toBeNull();
});

test('inside a coroutine, reports a stream that is already readable without waiting', function () {
    phasync::run(function () {
        [$a, $b] = ss_pair();
        \fwrite($b, 'x');

        $read = [$a];
        $write = null;
        $except = null;

        $start = \microtime(true);
        $result = hooked_stream_select($read, $write, $except, 1);
        $elapsed = \microtime(true) - $start;

        expect($result)->toBe(1);
        expect($read)->toBe([$a]);
        expect($elapsed)->toBeLessThan(0.1);
    });
});

test('inside a coroutine, a timeout with nothing ready returns 0 and clears the arrays', function () {
    phasync::run(function () {
        [$a, $b] = ss_pair();

        $read = [$a];
        $write = null;
        $except = null;
        $result = hooked_stream_select($read, $write, $except, 0, 20_000);

        expect($result)->toBe(0);
        expect($read)->toBe([]);
        expect($write)->toBeNull();
    });
});

test('inside a coroutine, waits cooperatively for a stream that becomes readable later', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        [$a, $b] = ss_pair();

        $selector = phasync::go(function () use ($a, &$log) {
            $log[] = 'select_start';
            $read = [$a];
            $write = null;
            $except = null;
            $result = hooked_stream_select($read, $write, $except, 5);
            $log[] = 'select_end';

            return [$result, $read];
        });

        phasync::go(function () use ($b, &$log) {
            phasync::sleep(0.02);
            \fwrite($b, 'x');
            $log[] = 'wrote';
        });

        $progress = phasync::go(function () use (&$log) {
            $log[] = 'progress_start';
            phasync::sleep(0.01);
            $log[] = 'progress_end';
        });

        [$result, $read] = phasync::await($selector);
        phasync::await($progress);

        expect($result)->toBe(1);
        expect($read)->toBe([$a]);
    });

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('select_end', $log));
    expect(\array_search('wrote', $log))->toBeLessThan(\array_search('select_end', $log));
});

test('inside a coroutine, races a read and a write candidate: only the ready one is reported', function () {
    phasync::run(function () {
        [$a, $b] = ss_pair(); // $a: readable once $b writes
        [$c, $d] = ss_pair(); // $c: writable immediately (fresh socket, empty buffer)
        \fwrite($b, 'x');

        $read = [$a];
        $write = [$c];
        $except = null;
        $result = hooked_stream_select($read, $write, $except, 1);

        expect($result)->toBe(2);
        expect($read)->toBe([$a]);
        expect($write)->toBe([$c]);
    });
});

test('inside a coroutine, leaves every candidate stream in blocking mode afterwards', function () {
    phasync::run(function () {
        [$a, $b] = ss_pair();
        \fwrite($b, 'x');
        [$c, $d] = ss_pair();

        $read = [$a];
        $write = [$c];
        $except = null;
        hooked_stream_select($read, $write, $except, 1);

        expect(\stream_get_meta_data($a)['blocked'])->toBeTrue();
        expect(\stream_get_meta_data($c)['blocked'])->toBeTrue();
    });
});
