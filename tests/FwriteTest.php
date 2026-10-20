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

test('inside a coroutine, leaves the stream in blocking mode afterwards', function () {
    phasync::run(function () {
        [$a, $b] = fwrite_pair();
        hooked_fwrite($a, 'x');

        expect(\stream_get_meta_data($a)['blocked'])->toBeTrue();
    });
});

test('fputs is an alias of fwrite', function () {
    phasync::run(function () {
        [$a, $b] = fwrite_pair();

        $result = \phasync\hooked\fputs($a, 'hello');

        expect($result)->toBe(5);
        expect(\fread($b, 5))->toBe('hello');
    });
});
