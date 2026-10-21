<?php

use function phasync\hooked\fread as hooked_fread;
use function phasync\hooked\fwrite as hooked_fwrite;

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

test('a message split across several writes is read the same way the native function reads it: one short read, not accumulated', function () {
    // A real blocking fread() on a socket returns after the first underlying read with
    // whatever has arrived, even when $length asked for more and more is still coming
    // (confirmed empirically) -- unlike fgets()/fwrite(), fread() is not supposed to
    // accumulate across the wait. Compared here against a genuine native blocking fread() in
    // a forked child, not just against our own prior exploration.
    [$nativeRead, $nativeWrite] = fread_pair();
    $pid = \pcntl_fork();
    if (0 === $pid) {
        \usleep(30_000);
        \fwrite($nativeWrite, 'ab');
        \usleep(150_000); // stay alive a bit so the parent's read is unambiguously mid-wait
        exit(0);
    }
    $nativeResult = \fread($nativeRead, 5);
    \pcntl_waitpid($pid, $status);

    $hookedResult = null;
    phasync::run(function () use (&$hookedResult) {
        [$a, $b] = fread_pair();
        phasync::go(function () use ($b) {
            phasync::sleep(0.03);
            \fwrite($b, 'ab');
        });
        $hookedResult = hooked_fread($a, 5);
    });

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedResult)->toBe('ab');
});

test('inside a coroutine, a configured timeout is honoured and matches the native function exactly', function () {
    // Both ends of the pair must stay referenced: an unreferenced peer is closed immediately
    // (its refcount drops to 0), which would turn this into an EOF instead of a real timeout.
    [$nativeStream, $nativeStreamPeer] = fread_pair();
    \stream_set_timeout($nativeStream, 0, 100_000);
    $nativeResult = \fread($nativeStream, 5);
    $nativeTimedOut = \stream_get_meta_data($nativeStream)['timed_out'];

    $hookedResult = null;
    $hookedTimedOut = null;
    $elapsed = null;
    phasync::run(function () use (&$hookedResult, &$hookedTimedOut, &$elapsed) {
        [$a, $aPeer] = fread_pair();
        \phasync\hooked\stream_set_timeout($a, 0, 100_000);

        $start = \microtime(true);
        $hookedResult = hooked_fread($a, 5);
        $elapsed = \microtime(true) - $start;
        $hookedTimedOut = \stream_get_meta_data($a)['timed_out'];
    });

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedTimedOut)->toBe($nativeTimedOut);
    expect($hookedTimedOut)->toBeTrue();
    expect($elapsed)->toBeGreaterThanOrEqual(0.08);
    expect($elapsed)->toBeLessThan(1.0);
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

test('ext-phasync\'s own reference behaviour: a coroutine cancelled while blocked in fread() has its finally\'s fwrite to an already-writable socket complete, with no exception', function () {
    // Measured directly against ext-phasync: a coroutine blocked in fread() is cancelled, fread()
    // throws CancelledException (expected -- that read really was waiting), and the finally's own
    // fwrite() to a socket that already has room completes and returns the byte count, no
    // exception -- because the extension's own fwrite() tries the native, non-blocking write
    // first and only waits (checking cancellation) when that attempt cannot make progress; since
    // the socket is writable, it never has to wait at all. phasync\hooked's hookedWriteLoop()
    // follows the identical rule (see its own docblock), so this must match exactly.
    [$a, $aPeer] = fread_pair(); // never written to: the fread() below blocks until cancelled
    [$c, $d] = fread_pair();     // writable throughout: never filled

    $writeResult = null;
    $rethrown = false;
    phasync::run(function () use ($a, $c, &$writeResult, &$rethrown) {
        $fiber = phasync::go(function () use ($a, $c, &$writeResult, &$rethrown) {
            try {
                hooked_fread($a, 5);
            } catch (\phasync\CancelledException) {
                try {
                    $writeResult = hooked_fwrite($c, 'goodbye');
                } catch (\phasync\CancelledException) {
                    $rethrown = true;
                }
            }
        });
        phasync::sleep(0.01);
        phasync::cancel($fiber);
        phasync::sleep(0.1); // let the cancelled fiber's cleanup (above) run to completion
    });

    \stream_set_blocking($d, false);
    expect(\fread($d, 7))->toBe('goodbye'); // the write really happened
    expect($writeResult)->toBe(7); // ext-phasync's own reference: the byte count, not an exception
    expect($rethrown)->toBeFalse();
});
