<?php

$sapi = new SapiDouble();
$exceptionClass = null;
try {
    \phasync\hooked\sapi(function () {
        echo 'x';
    }, $sapi);
} catch (\Throwable $e) {
    $exceptionClass = \get_class($e);
}

return ['exceptionClass' => $exceptionClass];
