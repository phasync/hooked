<?php

$sapi = new SapiDouble();
phasync::run(function () use ($sapi) {
    \phasync\hooked\sapi(function () {
        echo 'echo-ed ';
        print 'print-ed ';
        \printf('%s-ed ', 'printf');
        \var_dump('dumped');
        include __DIR__ . '/../inline_html.php';
    }, $sapi);
});

return [
    'output' => $sapi->drain(),
    'headersSent' => $sapi->headersSent,
];
