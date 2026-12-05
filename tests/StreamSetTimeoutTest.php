<?php

use function phasync\hooked\stream_set_timeout as hooked_stream_set_timeout;

function sst_pair(): array
{
    return \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
}

test('outside a coroutine, matches the native function', function () {
    [$a] = sst_pair();
    [$b] = sst_pair();

    expect(hooked_stream_set_timeout($a, 5, 250000))->toBe(\stream_set_timeout($b, 5, 250000));
});

test('records the timeout so phasync\hooked\streamTimeout() reports it', function () {
    [$a] = sst_pair();

    hooked_stream_set_timeout($a, 2, 500000);

    expect(\phasync\hooked\streamTimeout($a))->toBe(2.5);
});

test('a stream never explicitly given a timeout falls back to default_socket_timeout', function () {
    [$a] = sst_pair();

    $previous = \ini_set('default_socket_timeout', '7');
    try {
        expect(\phasync\hooked\streamTimeout($a))->toBe(7.0);
    } finally {
        \ini_set('default_socket_timeout', $previous);
    }
});

test('setting the timeout again updates what streamTimeout() reports', function () {
    [$a] = sst_pair();

    hooked_stream_set_timeout($a, 1, 0);
    expect(\phasync\hooked\streamTimeout($a))->toBe(1.0);

    hooked_stream_set_timeout($a, 3, 0);
    expect(\phasync\hooked\streamTimeout($a))->toBe(3.0);
});

test('inside a coroutine, still matches the native function (never blocks)', function () {
    phasync::run(function () {
        [$a] = sst_pair();
        [$b] = sst_pair();

        expect(hooked_stream_set_timeout($a, 1, 0))->toBe(\stream_set_timeout($b, 1, 0));
    });
});

test('a pipe, never explicitly timed out, has no native timeout concept: streamTimeout() is unbounded', function () {
    // cat's stdin is a pipe of its own, closed below: with the test run's STDIN, cat outlived the run
    $process = \proc_open('cat', [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => \STDERR], $pipes);

    $previous = \ini_set('default_socket_timeout', '1'); // must not affect a pipe
    try {
        expect(\phasync\hooked\streamTimeout($pipes[1]))->toBe(\PHP_FLOAT_MAX);
    } finally {
        \ini_set('default_socket_timeout', $previous);
    }

    \fclose($pipes[0]);
    \fclose($pipes[1]);
    \proc_close($process);
});

test('a hooked read on a pipe waits past a short default_socket_timeout, matching the native function', function () {
    // A pipe has no native timeout concept at all (confirmed empirically: stream_set_timeout()
    // on one is a no-op, returning false) -- a short default_socket_timeout must not make a
    // hooked read on one time out early the way it would on a socket.
    $previous = \ini_set('default_socket_timeout', '1');
    try {
        $descriptorSpec = [0 => \STDIN, 1 => ['pipe', 'w'], 2 => \STDERR];

        $nativeProcess = \proc_open('sleep 2; echo done', $descriptorSpec, $nativePipes);
        $nativeStart = \microtime(true);
        $nativeResult = \fread($nativePipes[1], 100);
        $nativeElapsed = \microtime(true) - $nativeStart;
        \fclose($nativePipes[1]);
        \proc_close($nativeProcess);

        $hookedResult = null;
        $hookedElapsed = null;
        phasync::run(function () use (&$hookedResult, &$hookedElapsed, $descriptorSpec) {
            $process = \proc_open('sleep 2; echo done', $descriptorSpec, $pipes);
            $start = \microtime(true);
            $hookedResult = \phasync\hooked\fread($pipes[1], 100);
            $hookedElapsed = \microtime(true) - $start;
            \fclose($pipes[1]);
            \phasync\hooked\proc_close($process);
        });

        expect($hookedResult)->toBe($nativeResult);
        expect($hookedResult)->toBe("done\n");
        expect($nativeElapsed)->toBeGreaterThanOrEqual(1.5); // past the 1s default_socket_timeout
        expect($hookedElapsed)->toBeGreaterThanOrEqual(1.5);
    } finally {
        \ini_set('default_socket_timeout', $previous);
    }
});

test('restores the stream\'s real native timeout at the start of the next hooked call, after a timeout left it forced tiny', function () {
    [$a, $aPeer] = sst_pair();
    \phasync\hooked\stream_set_timeout($a, 0, 200_000); // 200ms, the real timeout

    phasync::run(function () use ($a, $aPeer) {
        // Nothing has arrived yet: this times out, leaving $a's native timeout forced to
        // nativeTimeoutProbe()'s tiny value (confirmed by the other timeout tests elsewhere).
        $result = \phasync\hooked\fread($a, 10);
        expect($result)->toBe(false);
        expect(\stream_get_meta_data($a)['timed_out'])->toBeTrue();

        // A second hooked call on the same stream: its first action restores the real 200ms
        // timeout before doing anything else. This one succeeds (data is already available),
        // so -- unlike the first call -- nothing re-pollutes the native timeout afterwards.
        \fwrite($aPeer, 'x');
        $secondResult = \phasync\hooked\fread($a, 10);
        expect($secondResult)->toBe('x');
    });

    // Simulates untranslated code (phasync itself, an excluded library) using the stream
    // directly afterwards, outside this package's hooks: if the real timeout had not been
    // restored, this would time out almost instantly (the forced ~1ms); restored, it waits the
    // real ~200ms, same as a stream that was never touched by a timeout at all.
    $start = \microtime(true);
    $result = \fread($a, 10);
    $elapsed = \microtime(true) - $start;

    expect($result)->toBe(false);
    expect($elapsed)->toBeGreaterThanOrEqual(0.15);
});
