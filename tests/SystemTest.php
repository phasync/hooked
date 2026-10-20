<?php

use function phasync\hooked\system as hooked_system;

test('outside a coroutine, matches the native function', function () {
    \ob_start();
    $nativeResult = \system('printf "line1\nline2  \n"', $nativeCode);
    $nativeEchoed = \ob_get_clean();

    \ob_start();
    $hookedResult = hooked_system('printf "line1\nline2  \n"', $hookedCode);
    $hookedEchoed = \ob_get_clean();

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedCode)->toBe($nativeCode);
    expect($hookedEchoed)->toBe($nativeEchoed);
});

test('inside a coroutine, echoes the raw untrimmed bytes while returning the trimmed last line', function () {
    phasync::run(function () {
        \ob_start();
        $result = hooked_system('printf "line1\nline2  \n"', $code);
        $echoed = \ob_get_clean();

        expect($echoed)->toBe("line1\nline2  \n"); // raw, untouched
        expect($result)->toBe('line2'); // trimmed last line
        expect($code)->toBe(0);
    });
});

test('inside a coroutine, stderr is inherited, not captured', function () {
    $outputFile = \tempnam(\sys_get_temp_dir(), 'phasync_hooked_system_stderr_');

    phasync::run(function () use ($outputFile) {
        \ob_start();
        $result = hooked_system(\sprintf('{ echo out; echo err >&2; } 2> %s', \escapeshellarg($outputFile)), $code);
        $echoed = \ob_get_clean();

        expect($echoed)->toBe("out\n");
        expect($result)->toBe('out');
    });

    $stderr = \file_get_contents($outputFile);
    \unlink($outputFile);
    expect($stderr)->toBe("err\n");
});

test('inside a coroutine, returns an empty string when the command produces no output', function () {
    phasync::run(function () {
        \ob_start();
        $result = hooked_system('true', $code);
        $echoed = \ob_get_clean();

        expect($echoed)->toBe('');
        expect($result)->toBe('');
        expect($code)->toBe(0);
    });
});

test('inside a coroutine, waits cooperatively for a slow command while another coroutine makes progress', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        $runner = phasync::go(function () use (&$log) {
            $log[] = 'system_start';
            \ob_start();
            $result = hooked_system('sleep 0.05; echo done');
            \ob_get_clean();
            $log[] = 'system_end';

            return $result;
        });

        $progress = phasync::go(function () use (&$log) {
            $log[] = 'progress_start';
            phasync::sleep(0.01);
            $log[] = 'progress_end';
        });

        $result = phasync::await($runner);
        phasync::await($progress);

        expect($result)->toBe('done');
    });

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('system_end', $log));
});
