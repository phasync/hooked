<?php

/**
 * The same scripted sequence of ob_* operations, run once through real native functions (outside
 * any sapi() request -- this harness process's own router is installed, but untouched by rule 2:
 * nothing here is inside a request) and once through phasync\hooked's replacements (inside
 * sapi()), recording every callback invocation (name, phase, raw buffer) and the final visible
 * output for each, so the test can assert they are identical.
 */
function runSequence(callable $obStart, callable $obFlush, callable $obClean, callable $obEndFlush, array &$log): string
{
    $record = static function (string $who) use (&$log): \Closure {
        return static function (string $buf, int $phase) use ($who, &$log): string {
            $log[] = [$who, $phase, $buf];

            return \strtoupper($buf);
        };
    };
    $obStart($record('outer'), 0, \PHP_OUTPUT_HANDLER_STDFLAGS);
    $obStart($record('inner'), 4, \PHP_OUTPUT_HANDLER_STDFLAGS);
    echo 'ab';
    echo 'cd'; // inner's chunk_size (4) is reached: an automatic flush, phase START|WRITE
    echo 'ef';
    $obFlush(); // inner only: phase FLUSH
    echo 'gh';
    $obClean(); // inner only: phase CLEAN, discarded
    echo 'ij';
    $obEndFlush(); // ends inner: phase FINAL, forwarded into outer's own buffer
    $obEndFlush(); // ends outer: phase START|FINAL (its first call ever)

    return '';
}

$nativeLog = [];
\ob_start();
runSequence(\ob_start(...), \ob_flush(...), \ob_clean(...), \ob_end_flush(...), $nativeLog);
$nativeOutput = \ob_get_clean();

$sapi = new SapiDouble();
$hookedLog = [];
phasync::run(function () use ($sapi, &$hookedLog) {
    \phasync\hooked\sapi(function () use (&$hookedLog) {
        runSequence(
            \phasync\hooked\ob_start(...),
            \phasync\hooked\ob_flush(...),
            \phasync\hooked\ob_clean(...),
            \phasync\hooked\ob_end_flush(...),
            $hookedLog
        );
    }, $sapi);
});
$hookedOutput = $sapi->drain();

return [
    'nativeLog' => $nativeLog,
    'nativeOutput' => $nativeOutput,
    'hookedLog' => $hookedLog,
    'hookedOutput' => $hookedOutput,
];
