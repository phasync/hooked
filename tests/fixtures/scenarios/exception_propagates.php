<?php

$sapi = new SapiDouble();
$message = null;
phasync::run(function () use ($sapi, &$message) {
    try {
        \phasync\hooked\sapi(function () {
            echo 'before-throw';

            throw new \RuntimeException('boom');
        }, $sapi);
    } catch (\RuntimeException $e) {
        $message = $e->getMessage();
    }
});

return [
    'message' => $message,
    'output' => $sapi->drain(),
    'headersSent' => $sapi->headersSent,
];
