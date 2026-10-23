<?php

/**
 * Two requests, different session ids, interleaving via phasync::sleep() between touching
 * $_SESSION: proves $_SESSION (a plain global, unlike $_GET/$_COOKIE/etc, which \Scope itself
 * already isolates) never mixes between them.
 */

$dir = \sys_get_temp_dir() . '/phasync_hooked_session_iso_' . \bin2hex(\random_bytes(6));
\mkdir($dir);

$results = new \ArrayObject();

function runRequest(SapiDouble $sapi, string $label, string $dir, \ArrayObject $results): void
{
    (new \Scope())->run(\phasync::run(...), function () use ($sapi, $label, $dir, $results): void {
        \phasync\hooked\sapi(function () use ($label, $dir, $results): void {
            \phasync\hooked\session_save_path($dir);
            \phasync\hooked\session_start();
            $_SESSION['who'] = $label;
            \phasync::sleep(0.02);
            // If $_SESSION leaked between requests, this would now show the other one's label.
            $results[$label] = $_SESSION;
            \phasync\hooked\session_write_close();
        }, $sapi);
    });
}

$sapiA = new SapiDouble();
$sapiB = new SapiDouble();
phasync::run(function () use ($sapiA, $sapiB, $dir, $results) {
    $a = \phasync::go(runRequest(...), $sapiA, 'A', $dir, $results);
    $b = \phasync::go(runRequest(...), $sapiB, 'B', $dir, $results);
    \phasync::await($a);
    \phasync::await($b);
});

\array_map('unlink', \glob("{$dir}/sess_*"));
\rmdir($dir);

return $results->getArrayCopy();
