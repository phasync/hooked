<?php

$sapi = new SapiDouble();
$result = [];
phasync::run(function () use ($sapi, &$result) {
    \phasync\hooked\sapi(function () use (&$result) {
        echo 'x'; // this line's file/line is what headers_sent() should report
        $sent = \phasync\hooked\headers_sent($file, $line);
        $result = ['sent' => $sent, 'file' => $file, 'line' => $line];
    }, $sapi);
});

$result['thisFile'] = __FILE__;

return $result;
