<?php

declare(strict_types=1);

/**
 * Shared by Pest test files (required from `tests/Pest.php`) and scenario files run through
 * `sapi_harness.php` (required there too): runs `$code` as one request against a fresh
 * {@see SapiDouble}, and returns whatever `$code` itself returns.
 */
function run_in_sapi(\Closure $code): mixed
{
    $sapi = new SapiDouble();
    $result = null;
    \phasync::run(function () use ($sapi, $code, &$result) {
        \phasync\hooked\sapi(function () use ($code, &$result) {
            $result = $code();
        }, $sapi);
    });

    return $result;
}
