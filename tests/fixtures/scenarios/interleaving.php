<?php

/**
 * Two requests, each in its own Scope (as Swerve runs them -- see HttpConnection::serve()),
 * running concurrently in the same worker: each opens its own ob_start() level and echoes twice,
 * suspending with phasync::sleep() in between, so the two genuinely interleave. Confirms neither
 * request's output, headers or buffers ever mix into the other's.
 */

$sapiA = new SapiDouble();
$sapiB = new SapiDouble();
$log = new \ArrayObject();

function runRequest(SapiDouble $sapi, string $label, float $firstDelay, float $secondDelay, \ArrayObject $log): void
{
    (new \Scope())->run(\phasync::run(...), function () use ($sapi, $label, $firstDelay, $secondDelay, $log): void {
        \phasync\hooked\sapi(function () use ($label, $firstDelay, $secondDelay, $log): void {
            \phasync\hooked\header("X-Request: {$label}");
            \phasync\hooked\ob_start();
            echo "{$label}-1 ";
            $log[] = "{$label}-before-sleep-1";
            \phasync::sleep($firstDelay);
            $log[] = "{$label}-after-sleep-1";
            echo "{$label}-2 ";
            \phasync::sleep($secondDelay);
            echo "{$label}-3";
            \phasync\hooked\ob_end_flush();
        }, $sapi);
    });
}

phasync::run(function () use ($sapiA, $sapiB, $log) {
    $a = \phasync::go(runRequest(...), $sapiA, 'A', 0.02, 0.01, $log);
    $b = \phasync::go(runRequest(...), $sapiB, 'B', 0.01, 0.02, $log);
    \phasync::await($a);
    \phasync::await($b);
});

return [
    'outputA' => $sapiA->drain(),
    'outputB' => $sapiB->drain(),
    'headersA' => $sapiA->headersSent,
    'headersB' => $sapiB->headersSent,
    'log' => $log->getArrayCopy(),
];
