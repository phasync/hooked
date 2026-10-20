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
