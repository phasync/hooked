<?php

declare(strict_types=1);

/**
 * Runs one `tests/fixtures/scenarios/*.php` scenario in a true, fresh process, and prints its
 * result as JSON on this process's own stdout.
 *
 * Needed because real output -- `echo`, `print`, inline HTML -- can only reach
 * {@see \phasync\hooked\sapi()}'s router through PHP's *real* output-buffering stack
 * ({@see \phasync\hooked\ensureOutputRouterInstalled()}), and PHPUnit/Pest wraps every test in its
 * own real buffer *before* the test body runs, confirmed empirically: `ob_get_level()` is already
 * `2` at the start of an ordinary test, and that wrapping does not cascade its content down to a
 * lower level on every write the way `sapi()`'s own router (`ob_start($router, 1)`) does for a
 * request -- it is not flushed until the whole process ends. Run in-process, `sapi()`'s router
 * would sit *below* Pest's own buffer, correctly, but would then only ever receive bytes once
 * Pest's own buffer happens to flush them down (which, confirmed empirically, is "never, during an
 * ordinary test" -- the one call that did arrive showed up only at process shutdown, with every
 * request already long gone). A fresh process has nothing installed before this file's own first
 * `sapi()` call, so the router really is installed first, exactly as it would be in a real Swerve
 * worker.
 *
 * Usage: `php sapi_harness.php <scenario file>`. The scenario file is `require`d and must return
 * an array (anything `json_encode()` can serialize); that array is this process's entire stdout.
 */

require \dirname(__DIR__, 2) . '/vendor/autoload.php';
require \dirname(__DIR__) . '/SapiDouble.php';
require __DIR__ . '/helpers.php';

$result = require $argv[1];

// A scenario that provokes real output to leak past sapi()'s router on purpose (calling it
// outside a coroutine at all, say -- confirmed empirically that PHP's own output system falls
// back to passing bytes through raw when a real handler throws, rather than silently dropping
// them) can leave stray bytes on this process's stdout *before* this point. The marker lets
// run_sapi_scenario() find the JSON regardless.
echo "\0SAPI-HARNESS-RESULT\0" . \json_encode($result);
