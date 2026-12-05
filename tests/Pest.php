<?php

/*
|--------------------------------------------------------------------------
| Precondition: the phasync extension must not be loaded
|--------------------------------------------------------------------------
|
| phasync\hooked exists to make phasync's cooperative waiting work *without*
| the phasync extension (ext-phasync already overrides blocking functions
| itself, making this package redundant there). The whole suite is only
| meaningful without it, so fail loudly and immediately if it is present.
*/

if (\extension_loaded('phasync')) {
    throw new \RuntimeException('The phasync extension is loaded; phasync\hooked tests must run without it.');
}

require __DIR__ . '/SapiDouble.php';
require __DIR__ . '/fixtures/helpers.php';

// When the test run ends abruptly (killed, timed out), the reaper kills the php -S servers still
// listed: its stdin is a pipe only this process holds, so it sees EOF when this process exits.
$GLOBALS['hooked_reaper_list'] = (string) \tempnam(\sys_get_temp_dir(), 'hooked-test-groups-');
$GLOBALS['hooked_reaper'] = \proc_open(['setsid', \PHP_BINARY, __DIR__ . '/fixtures/reaper.php', $GLOBALS['hooked_reaper_list']], [0 => ['pipe', 'r']], $GLOBALS['hooked_reaper_pipes']);

/*
|--------------------------------------------------------------------------
| Install sapi()'s one real output handler before PHPUnit/Pest's own
|--------------------------------------------------------------------------
|
| sapi() itself only ever installs it lazily, on its first call -- but
| PHPUnit wraps every single test in its own pair of ob_start() calls (to
| detect "test printed output" / risky tests), confirmed empirically:
| ob_get_level() is already 2 at the start of an ordinary test, but 0 here,
| in this file, which runs once, before the test suite -- before PHPUnit's
| wrapping exists at all. If sapi()'s router installed lazily from inside a
| test instead, it would land *above* PHPUnit's per-test buffer rather than
| below it (confirmed: this broke every later test in the same process,
| since PHPUnit's end-of-test ob_get_clean() then popped sapi()'s router
| instead of its own buffer). Calling the installer here, at true nesting
| level 0, is what the README's "lazily, on the first sapi() call" promises
| for a real process -- which also never has anything installed before it.
*/
\phasync\hooked\ensureOutputRouterInstalled();

/**
 * Runs `tests/fixtures/scenarios/{$name}.php` in a fresh process (see `sapi_harness.php`'s own
 * docblock for why), and returns its decoded JSON result plus whatever it wrote to stderr (a test
 * expecting a warning/notice checks `stderr`, never stdout -- warnings go through `sapi()`'s own
 * output path like any other output, into the scenario's own JSON result, not this process's
 * stderr).
 *
 * @return array{result: mixed, stderr: string}
 */
function run_sapi_scenario(string $name): array
{
    $scenario = __DIR__ . '/fixtures/scenarios/' . $name . '.php';
    $process = \proc_open(
        [\PHP_BINARY, __DIR__ . '/fixtures/sapi_harness.php', $scenario],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $out = \stream_get_contents($pipes[1]);
    $err = \stream_get_contents($pipes[2]);
    \fclose($pipes[1]);
    \fclose($pipes[2]);
    $code = \proc_close($process);
    if (0 !== $code) {
        throw new \RuntimeException("sapi_harness.php ({$name}) exited with {$code}:\n{$err}");
    }
    $marker = "\0SAPI-HARNESS-RESULT\0";
    $pos = \strrpos($out, $marker);
    if (false === $pos) {
        throw new \RuntimeException("sapi_harness.php ({$name}) produced no result marker; stdout: {$out}");
    }

    return [
        'result' => \json_decode(\substr($out, $pos + \strlen($marker)), true),
        'leaked' => \substr($out, 0, $pos),
        'stderr' => $err,
    ];
}

uses()->afterEach(function (): void {
    session_temp_dir_cleanup();
})->in(__DIR__);
