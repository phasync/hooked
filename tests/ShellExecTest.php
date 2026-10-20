<?php

use function phasync\hooked\shell_exec as hooked_shell_exec;

test('outside a coroutine, matches the native function', function () {
    $nativeResult = \shell_exec('printf "line1  \nline2"');
    $hookedResult = hooked_shell_exec('printf "line1  \nline2"');

    expect($hookedResult)->toBe($nativeResult);
});

test('outside a coroutine, matches the native function for empty output', function () {
    $nativeResult = \shell_exec('true');
    $hookedResult = hooked_shell_exec('true');

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedResult)->toBeNull();
});

test('inside a coroutine, returns the raw captured stdout completely unmodified', function () {
    phasync::run(function () {
        $result = hooked_shell_exec('printf "line1  \nline2\t\nline3"');

        expect($result)->toBe("line1  \nline2\t\nline3");
    });
});

test('inside a coroutine, stderr is inherited, not captured', function () {
    $outputFile = \tempnam(\sys_get_temp_dir(), 'phasync_hooked_shell_exec_stderr_');

    phasync::run(function () use ($outputFile) {
        $result = hooked_shell_exec(\sprintf('{ echo out; echo err >&2; } 2> %s', \escapeshellarg($outputFile)));

        expect($result)->toBe("out\n");
    });

    $stderr = \file_get_contents($outputFile);
    \unlink($outputFile);
    expect($stderr)->toBe("err\n");
});

test('inside a coroutine, returns null (not an empty string) when the command produces no output', function () {
    phasync::run(function () {
        $result = hooked_shell_exec('true');

        expect($result)->toBeNull();
    });

    phasync::run(function () {
        $result = hooked_shell_exec('printf ""');

        expect($result)->toBeNull();
    });
});

test('inside a coroutine, waits cooperatively for a slow command while another coroutine makes progress', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        $runner = phasync::go(function () use (&$log) {
            $log[] = 'shell_exec_start';
            $result = hooked_shell_exec('sleep 0.05; echo done');
            $log[] = 'shell_exec_end';

            return $result;
        });

        $progress = phasync::go(function () use (&$log) {
            $log[] = 'progress_start';
            phasync::sleep(0.01);
            $log[] = 'progress_end';
        });

        $result = phasync::await($runner);
        phasync::await($progress);

        expect($result)->toBe("done\n");
    });

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('shell_exec_end', $log));
});
