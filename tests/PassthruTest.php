<?php

use function phasync\hooked\passthru as hooked_passthru;

test('outside a coroutine, matches the native function', function () {
    \ob_start();
    $nativeResult = \passthru('printf "line1\nline2  \n"', $nativeCode);
    $nativeEchoed = \ob_get_clean();

    \ob_start();
    $hookedResult = hooked_passthru('printf "line1\nline2  \n"', $hookedCode);
    $hookedEchoed = \ob_get_clean();

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedCode)->toBe($nativeCode);
    expect($hookedEchoed)->toBe($nativeEchoed);
});

test('inside a coroutine, echoes raw bytes byte-for-byte unmodified, including trailing whitespace', function () {
    phasync::run(function () {
        \ob_start();
        $result = hooked_passthru('printf "line1\nline2  \n\n"', $code);
        $echoed = \ob_get_clean();

        expect($echoed)->toBe("line1\nline2  \n\n");
        expect($result)->toBeNull();
        expect($code)->toBe(0);
    });
});

test('inside a coroutine, stderr is inherited, not captured', function () {
    $outputFile = \tempnam(\sys_get_temp_dir(), 'phasync_hooked_passthru_stderr_');

    phasync::run(function () use ($outputFile) {
        \ob_start();
        $result = hooked_passthru(\sprintf('{ echo out; echo err >&2; } 2> %s', \escapeshellarg($outputFile)), $code);
        $echoed = \ob_get_clean();

        expect($echoed)->toBe("out\n");
        expect($result)->toBeNull();
    });

    $stderr = \file_get_contents($outputFile);
    \unlink($outputFile);
    expect($stderr)->toBe("err\n");
});

test('inside a coroutine, returns null for a normal run even with a non-zero exit code', function () {
    phasync::run(function () {
        \ob_start();
        $result = hooked_passthru('exit 5', $code);
        \ob_get_clean();

        expect($result)->toBeNull();
        expect($code)->toBe(5);
    });
});

test('inside a coroutine, waits cooperatively for a slow command while another coroutine makes progress', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        $runner = phasync::go(function () use (&$log) {
            $log[] = 'passthru_start';
            \ob_start();
            hooked_passthru('sleep 0.05; echo done');
            $echoed = \ob_get_clean();
            $log[] = 'passthru_end';

            return $echoed;
        });

        $progress = phasync::go(function () use (&$log) {
            $log[] = 'progress_start';
            phasync::sleep(0.01);
            $log[] = 'progress_end';
        });

        $echoed = phasync::await($runner);
        phasync::await($progress);

        expect($echoed)->toBe("done\n");
    });

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('passthru_end', $log));
});
