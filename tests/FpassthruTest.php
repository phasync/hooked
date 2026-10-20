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
