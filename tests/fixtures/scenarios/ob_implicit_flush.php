<?php

$sapi = new SapiDouble();
phasync::run(function () use ($sapi) {
    \phasync\hooked\sapi(function () {
        \phasync\hooked\ob_implicit_flush(true);
        echo 'a';
        echo 'b';
    }, $sapi);
});

return ['flushCount' => $sapi->flushCount, 'output' => $sapi->drain()];
