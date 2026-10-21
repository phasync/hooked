<?php

use function phasync\hooked\fwrite as hooked_fwrite;

function fwrite_pair(): array
{
    return \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
}

test('outside a coroutine, matches the native function', function () {
    [$a, $b] = fwrite_pair();
    [$c, $d] = fwrite_pair();

    $hookedResult = hooked_fwrite($a, 'hello');
    $nativeResult = \fwrite($c, 'hello');

    expect($hookedResult)->toBe($nativeResult);
    expect(\fread($b, 5))->toBe(\fread($d, 5));
});

test('outside a coroutine, a $length shorter than $data matches the native function', function () {
    [$a, $b] = fwrite_pair();
    [$c, $d] = fwrite_pair();

    expect(hooked_fwrite($a, 'hello world', 5))->toBe(\fwrite($c, 'hello world', 5));
    expect(\fread($b, 5))->toBe(\fread($d, 5));
});

test('inside a coroutine, writes immediately when there is room', function () {
    phasync::run(function () {
        [$a, $b] = fwrite_pair();

        $start = \microtime(true);
        $result = hooked_fwrite($a, 'hello');
        $elapsed = \microtime(true) - $start;

        expect($result)->toBe(5);
        expect($elapsed)->toBeLessThan(0.1);
        expect(\fread($b, 5))->toBe('hello');
    });
});

test('inside a coroutine, waits cooperatively for room once the socket buffer is full', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        [$a, $b] = fwrite_pair();
        \stream_set_blocking($a, false);

        // Fill the kernel socket buffer so the next write on $a cannot complete immediately.
        $payload = \str_repeat('x', 65536);
        $filled = 0;
        while (true) {
            $n = @\fwrite($a, $payload);
            if (false === $n || 0 === $n) {
                break;
            }
            $filled += $n;
            if ($filled > 8 * 1024 * 1024) {
                break; // safety valve
            }
        }
        \stream_set_blocking($a, true);

        $writer = phasync::go(function () use ($a, &$log) {
            $log[] = 'write_start';
            hooked_fwrite($a, 'tail');
            $log[] = 'write_end';
        });

        $progress = phasync::go(function () use (&$log) {
            $log[] = 'progress_start';
            phasync::sleep(0.01);
            $log[] = 'progress_end';
        });

        // Drain $b so the writer's buffer has room again, after giving the other coroutine a
        // chance to make progress while the writer is still blocked.
        phasync::sleep(0.02);
        while ($filled > 0) {
            $chunk = \fread($b, 65536);
            if ('' === $chunk || false === $chunk) {
                break;
            }
            $filled -= \strlen($chunk);
        }

        phasync::await($writer);
        phasync::await($progress);
    });

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('write_end', $log));
});

test('a write larger than fits in one go is sent in full across several partial writes', function () {
    // A blocking fwrite() writes everything asked of it: confirmed empirically that filling a
    // socket's send buffer, then releasing room from another process mid-call, lets an
    // otherwise-blocked blocking fwrite() complete instead of returning a short write. This
    // proves the hooked version does the same across *several* rounds of partial room, not
    // just one.
    phasync::run(function () {
        [$a, $b] = fwrite_pair();
        \stream_set_blocking($a, false);

        $payload = \str_repeat('x', 65536);
        $filled = 0;
        while (true) {
            $n = @\fwrite($a, $payload);
            if (false === $n || 0 === $n) {
                break;
            }
            $filled += $n;
            if ($filled > 4 * 1024 * 1024) {
                break;
            }
        }
        \stream_set_blocking($a, true);

        $toSend = \str_repeat('y', 200_000); // clearly more than one round of freed room will fit
        $result = null;
        $writer = phasync::go(function () use ($a, $toSend, &$result) {
            $result = hooked_fwrite($a, $toSend);
        });

        // Drain in several small rounds, each only partially relieving the writer, forcing the
        // write loop to wait more than once before it can finish.
        $totalReceived = 0;
        $rounds = 0;
        while ($totalReceived < \strlen($toSend) + $filled) {
            phasync::sleep(0.01);
            $chunk = \fread($b, 20_000);
            if (false === $chunk || '' === $chunk) {
                break;
            }
            $totalReceived += \strlen($chunk);
            ++$rounds;
            if ($rounds > 200) {
                break; // safety valve
            }
        }

        phasync::await($writer);

        expect($rounds)->toBeGreaterThan(1); // confirms more than one wait round really happened
        expect($result)->toBe(\strlen($toSend));
    });
});

test('inside a coroutine, a configured timeout is honoured and matches the native function exactly', function () {
    // Confirmed empirically: a blocking fwrite() that cannot place everything within its
    // configured timeout reports the whole call as false, even counting whatever had already
    // been written in earlier internal attempts of the same call.
    [$nativeStream, $nativeStreamPeer] = fwrite_pair();
    \stream_set_blocking($nativeStream, false);
    while (true) {
        $n = @\fwrite($nativeStream, \str_repeat('x', 65536));
        if (false === $n || 0 === $n) {
            break;
        }
    }
    \stream_set_blocking($nativeStream, true);
    \stream_set_timeout($nativeStream, 0, 150_000);
    // Expected on both sides (confirmed to match exactly): the native send() notice that fires
    // for any timed-out fwrite(), not something specific to this package.
    \set_error_handler(static fn () => true);
    $nativeResult = \fwrite($nativeStream, 'more data that will not fit');
    \restore_error_handler();
    $nativeTimedOut = \stream_get_meta_data($nativeStream)['timed_out'];

    $hookedResult = null;
    $hookedTimedOut = null;
    phasync::run(function () use (&$hookedResult, &$hookedTimedOut) {
        [$a, $aPeer] = fwrite_pair();
        \stream_set_blocking($a, false);
        while (true) {
            $n = @\fwrite($a, \str_repeat('x', 65536));
            if (false === $n || 0 === $n) {
                break;
            }
        }
        \stream_set_blocking($a, true);
        \phasync\hooked\stream_set_timeout($a, 0, 150_000);

        \set_error_handler(static fn () => true);
        $hookedResult = hooked_fwrite($a, 'more data that will not fit');
        \restore_error_handler();
        $hookedTimedOut = \stream_get_meta_data($a)['timed_out'];
    });

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedResult)->toBe(false);
    expect($hookedTimedOut)->toBe($nativeTimedOut);
    expect($hookedTimedOut)->toBeTrue();
});

test('inside a coroutine, leaves the stream in blocking mode afterwards', function () {
    phasync::run(function () {
        [$a, $b] = fwrite_pair();
        hooked_fwrite($a, 'x');

        expect(\stream_get_meta_data($a)['blocked'])->toBeTrue();
    });
});

test('a cleanup write after a cancellation that already reached this fiber once elsewhere (its own first wait was cancelled) completes with no exception at all, when the socket already has room: it never has to wait', function () {
    // Unlike the old shielded-retry fix this replaces, there is nothing to shield here: a write
    // to an already-writable socket makes its native, non-blocking attempt first (rule 3) and
    // succeeds on that attempt alone, without ever calling phasync::writable() -- so this
    // fiber's already-sticky cancellation is never even checked, exactly like ext-phasync's own
    // fwrite() (see FreadTest.php's matching reference-behaviour case). No warning either, since
    // nothing was cut short: this write was never going to wait in the first place.
    [$a, $b] = fwrite_pair();
    $writeResult = null;
    $warned = false;
    \set_error_handler(function (int $errno, string $message) use (&$warned): bool {
        if (\str_contains($message, 'cut short')) {
            $warned = true;

            return true;
        }

        return false;
    }, \E_USER_WARNING);
    try {
        phasync::run(function () use ($a, &$writeResult) {
            $fiber = phasync::go(function () use ($a, &$writeResult) {
                try {
                    phasync::sleep(10); // the first wait: this is what gets cancelled
                } catch (\phasync\CancelledException) {
                    $writeResult = hooked_fwrite($a, 'bye'); // the cleanup write: no second wait needed
                }
            });
            phasync::sleep(0.01);
            phasync::cancel($fiber);
            phasync::sleep(0.1); // let the cancelled fiber's cleanup (above) run to completion
        });
    } finally {
        \restore_error_handler();
    }

    \stream_set_blocking($b, false);
    expect(\fread($b, 3))->toBe('bye'); // the native fwrite() a blocking call would have made: it happened
    expect($writeResult)->toBe(3); // the byte count, not an exception -- ext-phasync's own behaviour
    expect($warned)->toBeFalse();
});

test('a cleanup write after a second cancellation still throws when the socket genuinely has no room: the write really does have to wait', function () {
    // The other half of the rule: cancellation surfaces exactly where a real wait happens, no
    // more and no less. Filling the send buffer first means this write cannot make progress on
    // its first, non-blocking attempt, so it must call phasync::writable() -- and that is where
    // this fiber's already-sticky cancellation (from its own earlier, cancelled wait) throws,
    // matching what a real wait would do with the extension too.
    [$a, $b] = fwrite_pair();
    \stream_set_blocking($a, false);
    while (true) {
        $n = @\fwrite($a, \str_repeat('x', 65536));
        if (false === $n || 0 === $n) {
            break;
        }
    }
    \stream_set_blocking($a, true);

    $rethrown = false;
    phasync::run(function () use ($a, &$rethrown) {
        $fiber = phasync::go(function () use ($a, &$rethrown) {
            try {
                phasync::sleep(10); // the first wait: this is what gets cancelled
            } catch (\phasync\CancelledException) {
                try {
                    hooked_fwrite($a, 'bye'); // the socket is full: this really has to wait
                } catch (\phasync\CancelledException) {
                    $rethrown = true;
                }
            }
        });
        phasync::sleep(0.01);
        phasync::cancel($fiber);
        phasync::sleep(0.1);
    });

    expect($rethrown)->toBeTrue();
});

test('fputs is an alias of fwrite', function () {
    phasync::run(function () {
        [$a, $b] = fwrite_pair();

        $result = \phasync\hooked\fputs($a, 'hello');

        expect($result)->toBe(5);
        expect(\fread($b, 5))->toBe('hello');
    });
});
