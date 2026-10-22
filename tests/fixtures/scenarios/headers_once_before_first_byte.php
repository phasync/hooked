<?php

$sapi = new SapiDouble();
phasync::run(function () use ($sapi) {
    \phasync\hooked\sapi(function () {
        echo 'first';
        echo 'second';
    }, $sapi);
});

return [
    'output' => $sapi->drain(),
    'headersSent' => $sapi->headersSent,
];
