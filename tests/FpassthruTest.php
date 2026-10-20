<?php

use function phasync\hooked\fpassthru as hooked_fpassthru;

function fpt_pair(): array
{
    return \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
}

test('outside a coroutine, matches the native function', function () {
    [$a, $b] = fpt_pair();
    \fwrite($b, 'hello world');
    \fclose($b);

    \ob_start();
    $result = hooked_fpassthru($a);
    $output = \ob_get_clean();

    expect($result)->toBe(11);
    expect($output)->toBe('hello world');
});

test('inside a coroutine, echoes what is already available and returns the byte count', function () {
    phasync::run(function () {
        [$a, $b] = fpt_pair();
        \fwrite($b, 'hello world');
        \fclose($b);

        \ob_start();
        $result = hooked_fpassthru($a);
        $output = \ob_get_clean();

        expect($result)->toBe(11);
        expect($output)->toBe('hello world');
    });
});

test('inside a coroutine, waits cooperatively across several writes, echoing as data arrives', function () {
    $log = [];
    $output = null;
    phasync::run(function () use (&$log, &$output) {
        [$a, $b] = fpt_pair();

        $reader = phasync::go(function () use ($a, &$log, &$output) {
            $log[] = 'read_start';
            \ob_start();
            $count = hooked_fpassthru($a);
            $output = \ob_get_clean();
            $log[] = 'read_end';

            return $count;
        });

        phasync::go(function () use ($b, &$log) {
            \fwrite($b, 'first-');
            phasync::sleep(0.02);
            \fwrite($b, 'second');
            \fclose($b);
            $log[] = 'writer_done';
        });

        $progress = phasync::go(function () use (&$log) {
            $log[] = 'progress_start';
            phasync::sleep(0.01);
            $log[] = 'progress_end';
        });

        $count = phasync::await($reader);
        phasync::await($progress);

        expect($count)->toBe(12);
    });

    expect($output)->toBe('first-second');
    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('read_end', $log));
});

test('inside a coroutine, leaves the stream in blocking mode afterwards', function () {
    phasync::run(function () {
        [$a, $b] = fpt_pair();
        \fwrite($b, 'x');
        \fclose($b);

        \ob_start();
        hooked_fpassthru($a);
        \ob_end_clean();

        expect(\stream_get_meta_data($a)['blocked'])->toBeTrue();
    });
});

test('inside a coroutine, a configured timeout is honoured and matches the native function exactly', function () {
    [$nativeStream, $nativeStreamPeer] = fpt_pair();
    \fwrite($nativeStreamPeer, 'partial-no-eof-yet');
    \stream_set_timeout($nativeStream, 0, 150_000);
    \ob_start();
    $nativeResult = \fpassthru($nativeStream);
    $nativeOutput = \ob_get_clean();
    $nativeTimedOut = \stream_get_meta_data($nativeStream)['timed_out'];

    $hookedResult = null;
    $hookedOutput = null;
    $hookedTimedOut = null;
    phasync::run(function () use (&$hookedResult, &$hookedOutput, &$hookedTimedOut) {
        [$a, $aPeer] = fpt_pair();
        \fwrite($aPeer, 'partial-no-eof-yet');
        \phasync\hooked\stream_set_timeout($a, 0, 150_000);
        \ob_start();
        $hookedResult = hooked_fpassthru($a);
        $hookedOutput = \ob_get_clean();
        $hookedTimedOut = \stream_get_meta_data($a)['timed_out'];
    });

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedOutput)->toBe($nativeOutput);
    expect($hookedOutput)->toBe('partial-no-eof-yet');
    expect($hookedTimedOut)->toBe($nativeTimedOut);
    expect($hookedTimedOut)->toBeTrue();
});
