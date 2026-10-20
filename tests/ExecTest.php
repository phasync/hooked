<?php

use function phasync\hooked\exec as hooked_exec;

test('outside a coroutine, matches the native function', function () {
    $nativeResult = \exec('printf "a\n\n\nb\n\n"', $nativeOutput, $nativeCode);
    $hookedResult = hooked_exec('printf "a\n\n\nb\n\n"', $hookedOutput, $hookedCode);

    expect($hookedResult)->toBe($nativeResult);
    expect($hookedOutput)->toBe($nativeOutput);
    expect($hookedCode)->toBe($nativeCode);
});

test('inside a coroutine, captures stdout and the exit code', function () {
    phasync::run(function () {
        $result = hooked_exec('echo hello', $output, $code);

        expect($result)->toBe('hello');
        expect($output)->toBe(['hello']);
        expect($code)->toBe(0);
    });
});

test('inside a coroutine, stderr is inherited, not captured', function () {
    $outputFile = \tempnam(\sys_get_temp_dir(), 'phasync_hooked_exec_stderr_');

    phasync::run(function () use ($outputFile) {
        $result = hooked_exec(\sprintf('{ echo out; echo err >&2; } 2> %s', \escapeshellarg($outputFile)), $output, $code);

        expect($result)->toBe('out');
        expect($output)->toBe(['out']);
    });

    $stderr = \file_get_contents($outputFile);
    \unlink($outputFile);
    expect($stderr)->toBe("err\n");
});

test('inside a coroutine, appends to an already-populated $output array, like the native function', function () {
    phasync::run(function () {
        $output = ['preexisting'];
        $result = hooked_exec('echo hello', $output, $code);

        expect($output)->toBe(['preexisting', 'hello']);
        expect($result)->toBe('hello');
    });
});

test('inside a coroutine, splits lines, rtrims trailing whitespace, and drops exactly one trailing empty segment', function () {
    phasync::run(function () {
        $result = hooked_exec('printf "line1  \nline2\t\nline3"', $output, $code);

        expect($output)->toBe(['line1', 'line2', 'line3']);
        expect($result)->toBe('line3');
    });

    phasync::run(function () {
        $result = hooked_exec('printf "a\n\n\nb\n\n"', $output, $code);

        expect($output)->toBe(['a', '', '', 'b', '']);
        expect($result)->toBe('');
    });

    phasync::run(function () {
        $result = hooked_exec('printf "leading  \n  leading2"', $output, $code);

        // Only trailing whitespace is trimmed, never leading.
        expect($output)->toBe(['leading', '  leading2']);
        expect($result)->toBe('  leading2');
    });
});

test('inside a coroutine, a command with no trailing newline produces one line with no trailing empty dropped', function () {
    phasync::run(function () {
        $result = hooked_exec('printf "noeol"', $output, $code);

        expect($output)->toBe(['noeol']);
        expect($result)->toBe('noeol');
    });
});

test('inside a coroutine, entirely empty output gives an empty array and an empty string return value', function () {
    phasync::run(function () {
        $result = hooked_exec('true', $output, $code);

        expect($output)->toBe([]);
        expect($result)->toBe('');
        expect($code)->toBe(0);
    });
});

test('inside a coroutine, a non-zero exit code is captured', function () {
    phasync::run(function () {
        hooked_exec('exit 5', $output, $code);

        expect($code)->toBe(5);
    });
});

test('inside a coroutine, waits cooperatively for a slow command while another coroutine makes progress', function () {
    $log = [];
    phasync::run(function () use (&$log) {
        $runner = phasync::go(function () use (&$log) {
            $log[] = 'exec_start';
            $result = hooked_exec('sleep 0.05; echo done', $output, $code);
            $log[] = 'exec_end';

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

    expect(\array_search('progress_end', $log))->toBeLessThan(\array_search('exec_end', $log));
});
