<?php

$sapi = new SapiDouble('body');
$returned = null;
phasync::run(function () use ($sapi, &$returned) {
    \phasync\hooked\sapi(function () use (&$returned) {
        $returned = \phasync\hooked\readfile('php://input');
    }, $sapi);
});

return ['returned' => $returned, 'output' => $sapi->drain()];
