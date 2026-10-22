<?php

$sapi = new SapiDouble();
$observed = [];
phasync::run(function () use ($sapi, &$observed) {
    \phasync\hooked\sapi(function () use ($sapi, &$observed) {
        echo 'first';
        $observed[] = \phasync\hooked\connection_aborted();
        $observed[] = \phasync\hooked\connection_status();
        $sapi->breakConnection(); // the server end closes: the next write fails
        echo 'second'; // discarded: the write fails, and later output is discarded
        \phasync::sleep(0.01); // let the writer coroutine actually attempt (and fail) the write
        $observed[] = \phasync\hooked\connection_aborted();
        $observed[] = \phasync\hooked\connection_status();
        echo 'third'; // also discarded
    }, $sapi);
});

return ['observed' => $observed];
