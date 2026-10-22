<?php

$outer = new SapiDouble();
$inner = new SapiDouble();
phasync::run(function () use ($outer, $inner) {
    \phasync\hooked\sapi(function () use ($inner) {
        echo 'outer-before ';
        (new \Scope())->run(function () use ($inner) {
            \phasync\hooked\sapi(function () {
                echo 'inner';
            }, $inner);
        });
        echo ' outer-after';
    }, $outer);
});

return [
    'outer' => $outer->drain(),
    'inner' => $inner->drain(),
];
