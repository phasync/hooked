<?php

use function phasync\hooked\stream_copy_to_stream as hooked_stream_copy_to_stream;

function scts_pair(): array
{
    return \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
}

test('outside a coroutine, matches the native function', function () {
    [$a, $junk] = scts_pair();
    \fwrite($junk, 'hello world');
    \fclose($junk);
    $dest1 = \fopen('php://memory', 'r+');

    [$b, $junk2] = scts_pair();
    \fwrite($junk2, 'hello world');
    \fclose($junk2);
    $dest2 = \fopen('php://memory', 'r+');

    $hookedResult = hooked_stream_copy_to_stream($a, $dest1);
    $nativeResult = \stream_copy_to_stream($b, $dest2);

    \rewind($dest1);
    \rewind($dest2);

    expect($hookedResult)->toBe($nativeResult);
    expect(\stream_get_contents($dest1))->toBe(\stream_get_contents($dest2));
});

test('outside a coroutine, a seek failure on the source warns and returns false like the native function', function () {
    [$a, $junk] = scts_pair();
    $dest1 = \fopen('php://memory', 'r+');
    [$b, $junk2] = scts_pair();
    $dest2 = \fopen('php://memory', 'r+');

    $nativeWarning = null;
    \set_error_handler(function (int $errno, string $message) use (&$nativeWarning) {
        $nativeWarning ??= $message; // keep the first of the two warnings

        return true;
    });
    $nativeResult = \stream_copy_to_stream($b, $dest2, null, 5);
    \restore_error_handler();

    $hookedWarning = null;
    \set_error_handler(function (int $errno, string $message) use (&$hookedWarning) {
        $hookedWarning ??= $message;

        return true;
    });
    $hookedResult = hooked_stream_copy_to_stream($a, $dest1, null, 5);
    \restore_error_handler();

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedResult)->toBe(false);
    // The wrapping warning's text matches; see stream_copy_to_stream.php's docblock for the one
    // warning (the engine's own "Stream does not support seeking", naming whichever built-in
    // function is executing) that cannot match exactly.
    expect($nativeWarning)->toContain('Stream does not support seeking');
    expect($hookedWarning)->toContain('Stream does not support seeking');
});

test('inside a coroutine, copies what is already available and returns the byte count', function () {
    phasync::run(function () {
        [$a, $b] = scts_pair();
        \fwrite($b, 'hello world');
        \fclose($b);
        $dest = \fopen('php://memory', 'r+');

        $result = hooked_stream_copy_to_stream($a, $dest);
        \rewind($dest);

        expect($result)->toBe(11);
        expect(\stream_get_contents($dest))->toBe('hello world');
    });
});

test('inside a coroutine, a length and an offset behave like the native function', function () {
    phasync::run(function () {
        // $offset needs a seekable source; stream_copy_to_stream() does not fall back to
        // discard-reading for one that cannot seek (see the function's docblock).
        $a = \fopen('php://memory', 'r+');
        \fwrite($a, '0123456789');
        \rewind($a);
        $dest = \fopen('php://memory', 'r+');

        $result = hooked_stream_copy_to_stream($a, $dest, 4, 3);
        \rewind($dest);

        expect($result)->toBe(4);
        expect(\stream_get_contents($dest))->toBe('3456');
    });
});

test('inside a coroutine, waits cooperatively while copying from a source that arrives in parts', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        [$a, $b] = scts_pair();
        $dest = \fopen('php://memory', 'r+');

        $copier = phasync::go(function () use ($a, $dest, &$log) {
            $log[] = 'copy_start';
            $count = hooked_stream_copy_to_stream($a, $dest);
            $log[] = 'copy_end';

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

        $count = phasync::await($copier);
        phasync::await($progress);

        \rewind($dest);
        expect($count)->toBe(12);
        expect(\stream_get_contents($dest))->toBe('first-second');
    });

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('copy_end', $log));
});

test('inside a coroutine, leaves both streams in blocking mode afterwards', function () {
    phasync::run(function () {
        [$a, $b] = scts_pair();
        \fwrite($b, 'x');
        \fclose($b);
        [$destRead, $dest] = scts_pair();

        hooked_stream_copy_to_stream($a, $dest);

        expect(\stream_get_meta_data($a)['blocked'])->toBeTrue();
        expect(\stream_get_meta_data($dest)['blocked'])->toBeTrue();
    });
});

test('inside a coroutine, a configured timeout on the source is honoured and matches the native function exactly', function () {
    [$nativeSource, $nativeSourcePeer] = scts_pair();
    \fwrite($nativeSourcePeer, 'partial-no-eof-yet');
    \stream_set_timeout($nativeSource, 0, 150_000);
    $nativeDest = \fopen('php://memory', 'r+');
    $nativeResult = \stream_copy_to_stream($nativeSource, $nativeDest);
    $nativeTimedOut = \stream_get_meta_data($nativeSource)['timed_out'];
    \rewind($nativeDest);
    $nativeDestContent = \stream_get_contents($nativeDest);

    $hookedResult = null;
    $hookedTimedOut = null;
    $hookedDestContent = null;
    phasync::run(function () use (&$hookedResult, &$hookedTimedOut, &$hookedDestContent) {
        [$a, $aPeer] = scts_pair();
        \fwrite($aPeer, 'partial-no-eof-yet');
        \phasync\hooked\stream_set_timeout($a, 0, 150_000);
        $dest = \fopen('php://memory', 'r+');

        $hookedResult = hooked_stream_copy_to_stream($a, $dest);
        $hookedTimedOut = \stream_get_meta_data($a)['timed_out'];
        \rewind($dest);
        $hookedDestContent = \stream_get_contents($dest);
    });

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedDestContent)->toBe($nativeDestContent);
    expect($hookedDestContent)->toBe('partial-no-eof-yet');
    expect($hookedTimedOut)->toBe($nativeTimedOut);
    expect($hookedTimedOut)->toBeTrue();
});
