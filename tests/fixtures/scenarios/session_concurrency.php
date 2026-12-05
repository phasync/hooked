<?php

/**
 * A (long hold) and B (short hold) both open the same session id; C opens a different one. A
 * starts first and holds the lock; B must wait for it (cooperatively -- other coroutines, C
 * included, run meanwhile); C runs and finishes entirely while A still holds its lock.
 */

\ini_set('session.use_strict_mode', '0'); // on by default from PHP 8.6: it would refuse the ids below
$dir = \sys_get_temp_dir() . '/phasync_hooked_session_scn_' . \bin2hex(\random_bytes(6));
\mkdir($dir);

$log = new \ArrayObject();
$sameId = 'sameid00000000000000000000000001';
$differentId = 'differentid0000000000000000000002';

function runRequest(SapiDouble $sapi, string $label, string $id, string $dir, \ArrayObject $log, float $holdTime): void
{
    (new \Scope())->run(\phasync::run(...), function () use ($sapi, $label, $id, $dir, $log, $holdTime): void {
        \phasync\hooked\sapi(function () use ($label, $id, $dir, $log, $holdTime): void {
            \phasync\hooked\session_save_path($dir);
            \phasync\hooked\session_id($id);
            $log[] = "{$label}-before-start";
            \phasync\hooked\session_start();
            $log[] = "{$label}-started";
            $_SESSION['count'] = ($_SESSION['count'] ?? 0) + 1;
            \phasync::sleep($holdTime);
            $log[] = "{$label}-before-close";
            \phasync\hooked\session_write_close();
            $log[] = "{$label}-closed";
        }, $sapi);
    });
}

$sapiA = new SapiDouble();
$sapiB = new SapiDouble();
$sapiC = new SapiDouble();
phasync::run(function () use ($sapiA, $sapiB, $sapiC, $dir, $log, $sameId, $differentId) {
    $a = \phasync::go(runRequest(...), $sapiA, 'A', $sameId, $dir, $log, 0.05);
    $b = \phasync::go(runRequest(...), $sapiB, 'B', $sameId, $dir, $log, 0.01);
    $c = \phasync::go(runRequest(...), $sapiC, 'C', $differentId, $dir, $log, 0.02);
    \phasync::await($a);
    \phasync::await($b);
    \phasync::await($c);
});

$sameIdFinal = \unserialize(\explode('|', \file_get_contents("{$dir}/sess_{$sameId}"))[1]);
$differentIdFinal = \unserialize(\explode('|', \file_get_contents("{$dir}/sess_{$differentId}"))[1]);

\array_map('unlink', \glob("{$dir}/sess_*"));
\rmdir($dir);

return [
    'log' => $log->getArrayCopy(),
    'sameIdFinalCount' => $sameIdFinal,
    'differentIdFinalCount' => $differentIdFinal,
];
