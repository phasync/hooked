<?php

use function phasync\hooked\fgetcsv as hooked_fgetcsv;

function fgetcsv_pair(): array
{
    return \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
}

test('outside a coroutine, matches the native function on a plain file', function () {
    $path = \tempnam(\sys_get_temp_dir(), 'phasync_hooked_');
    \file_put_contents($path, "a,b,c\n1,2,3\n");
    $f1 = \fopen($path, 'r');
    $f2 = \fopen($path, 'r');

    expect(hooked_fgetcsv($f1))->toBe(\fgetcsv($f2, null, ',', '"', '\\'));
    expect(hooked_fgetcsv($f1))->toBe(\fgetcsv($f2, null, ',', '"', '\\'));

    \fclose($f1);
    \fclose($f2);
    \unlink($path);
});

test('outside a coroutine, matches the native function on a socket', function () {
    [$a, $junkA] = fgetcsv_pair();
    [$b, $junkB] = fgetcsv_pair();
    \fwrite($junkA, "a,b,c\n");
    \fwrite($junkB, "a,b,c\n");

    expect(hooked_fgetcsv($a))->toBe(\fgetcsv($b, null, ',', '"', '\\'));
});

test('outside a coroutine, matches the native function with a non-default separator and enclosure', function () {
    [$a, $junkA] = fgetcsv_pair();
    [$b, $junkB] = fgetcsv_pair();
    \fwrite($junkA, "'hello; world';2;3\n");
    \fwrite($junkB, "'hello; world';2;3\n");

    expect(hooked_fgetcsv($a, null, ';', "'"))->toBe(\fgetcsv($b, null, ';', "'", '\\'));
});

test('outside a coroutine, matches the native function at EOF', function () {
    $path = \tempnam(\sys_get_temp_dir(), 'phasync_hooked_');
    \file_put_contents($path, '');
    $f1 = \fopen($path, 'r');
    $f2 = \fopen($path, 'r');

    expect(hooked_fgetcsv($f1))->toBe(\fgetcsv($f2, null, ',', '"', '\\'));
    expect(hooked_fgetcsv($f1))->toBe(false);

    \fclose($f1);
    \fclose($f2);
    \unlink($path);
});

test('inside a coroutine, reads a record that is already available without waiting', function () {
    phasync::run(function () {
        [$a, $b] = fgetcsv_pair();
        \fwrite($b, "hello,world,1\n");

        $start = \microtime(true);
        $result = hooked_fgetcsv($a);
        $elapsed = \microtime(true) - $start;

        expect($result)->toBe(['hello', 'world', '1']);
        expect($elapsed)->toBeLessThan(0.1);
    });
});

test('inside a coroutine, a non-default separator and enclosure are passed through correctly', function () {
    phasync::run(function () {
        [$a, $b] = fgetcsv_pair();
        \fwrite($b, "'hello; world';2;3\n");

        $result = hooked_fgetcsv($a, null, ';', "'");

        expect($result)->toBe(['hello; world', '2', '3']);
    });
});

test('inside a coroutine, PHP\'s own read buffer is used without waiting for the socket', function () {
    phasync::run(function () {
        [$a, $b] = fgetcsv_pair();
        \fwrite($b, "aa,bb,cc\n");
        // Prime PHP's internal read buffer with more than this fgetcsv() will consume.
        \fread($a, 1);
        expect(\stream_get_meta_data($a)['unread_bytes'])->toBeGreaterThan(0);

        $result = hooked_fgetcsv($a);

        expect($result)->toBe(['a', 'bb', 'cc']);
    });
});

test('inside a coroutine, waits cooperatively for a record that has not arrived yet', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        [$a, $b] = fgetcsv_pair();

        $reader = phasync::go(function () use ($a, &$log) {
            $log[] = 'read_start';
            $result = hooked_fgetcsv($a);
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
            \fwrite($b, "hello,world,1\n");
            $log[] = 'wrote';
        });

        $result = phasync::await($reader);
        phasync::await($progress);

        expect($result)->toBe(['hello', 'world', '1']);
    });

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('read_end', $log));
    expect(\array_search('wrote', $log))->toBeLessThan(\array_search('read_end', $log));
});

test('inside a coroutine, leaves the stream in blocking mode afterwards', function () {
    phasync::run(function () {
        [$a, $b] = fgetcsv_pair();
        \fwrite($b, "x,y\n");
        hooked_fgetcsv($a);
        expect(\stream_get_meta_data($a)['blocked'])->toBeTrue();
    });
});

test('a record split across several socket writes, with no quoted newline, matches the native function', function () {
    $m = \fopen('php://memory', 'r+');
    \fwrite($m, "hello,world,1\n");
    \rewind($m);
    $nativeResult = \fgetcsv($m, null, ',', '"', '\\');

    $hookedResult = null;
    phasync::run(function () use (&$hookedResult) {
        [$a, $b] = fgetcsv_pair();
        phasync::go(function () use ($b) {
            phasync::sleep(0.02);
            \fwrite($b, 'hello,wor');
            phasync::sleep(0.02);
            \fwrite($b, "ld,1\n");
        });
        $hookedResult = hooked_fgetcsv($a);
    });

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedResult)->toBe(['hello', 'world', '1']);
});

test('a quoted field spanning more than one line is read as one record, matching the native function', function () {
    $raw = "a,\"multi\nline\nfield\",c\n";
    $m = \fopen('php://memory', 'r+');
    \fwrite($m, $raw);
    \rewind($m);
    $nativeResult = \fgetcsv($m, null, ',', '"', '\\');

    $hookedResult = null;
    phasync::run(function () use (&$hookedResult, $raw) {
        [$a, $b] = fgetcsv_pair();
        phasync::go(function () use ($b, $raw) {
            // Split the raw bytes across several delayed writes, deliberately cutting the
            // writes in the middle of the quoted, multi-line field.
            $parts = [
                \substr($raw, 0, 10),  // 'a,"multi\nl'
                \substr($raw, 10, 6),  // 'ine\nfi'
                \substr($raw, 16),     // 'eld",c\n'
            ];
            foreach ($parts as $part) {
                phasync::sleep(0.02);
                \fwrite($b, $part);
            }
        });
        $hookedResult = hooked_fgetcsv($a);
    });

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedResult)->toBe(['a', "multi\nline\nfield", 'c']);
});

test('a quoted field containing an escaped enclosure does not end the field early', function () {
    $raw = 'a,"has \\" inside",c' . "\n";
    $m = \fopen('php://memory', 'r+');
    \fwrite($m, $raw);
    \rewind($m);
    $nativeResult = \fgetcsv($m, null, ',', '"', '\\');

    $hookedResult = null;
    phasync::run(function () use (&$hookedResult, $raw) {
        [$a, $b] = fgetcsv_pair();
        \fwrite($b, $raw);
        $hookedResult = hooked_fgetcsv($a);
    });

    expect($hookedResult)->toBe($nativeResult);
});

test('inside a coroutine, a configured timeout is honoured and matches the native function exactly', function () {
    [$nativeStream, $nativeStreamPeer] = fgetcsv_pair();
    \fwrite($nativeStreamPeer, 'a,b,incomplete-no-newline');
    \stream_set_timeout($nativeStream, 0, 150_000);
    $nativeResult = \fgetcsv($nativeStream, null, ',', '"', '\\');
    $nativeTimedOut = \stream_get_meta_data($nativeStream)['timed_out'];

    $hookedResult = null;
    $hookedTimedOut = null;
    phasync::run(function () use (&$hookedResult, &$hookedTimedOut) {
        [$a, $aPeer] = fgetcsv_pair();
        \fwrite($aPeer, 'a,b,incomplete-no-newline');
        \phasync\hooked\stream_set_timeout($a, 0, 150_000);
        $hookedResult = hooked_fgetcsv($a);
        $hookedTimedOut = \stream_get_meta_data($a)['timed_out'];
    });

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedTimedOut)->toBe($nativeTimedOut);
    expect($hookedTimedOut)->toBeTrue();
});
