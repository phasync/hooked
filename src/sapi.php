<?php

namespace phasync\hooked;

/**
 * Userland replacement for {@see \phasync\ext\sapi()} (ext-phasync's), for a host running requests
 * without the extension (Swerve, without `--ext`): runs `$code` as one web request. While it runs,
 * and in every fiber started inside it (sharing its `\Scope`, the same way `phasync::run()`/
 * `phasync::go()` nest inside whichever one is current), `echo`, output buffering, `header()`,
 * `headers_list()`, `http_response_code()`, `setcookie()`, `php://input`, `request_parse_body()`
 * and the session (`session_start()` and the rest of the `session_*` family) are that request's
 * own, so many requests interleave in one worker -- see this package's README for the full
 * "sapi()" section, and `phasync.stub.php` in phasync-ext for the contract this matches. An
 * active session is written and closed the way RSHUTDOWN would ({@see closeSessionAtRequestEnd()}),
 * when `$code` returns or throws.
 *
 * Does not create, enter or read a `\Scope` itself: the request's own state hangs on
 * `\Scope::getCurrent()` at the moment this is called ({@see requestStateTable()}), exactly the
 * way {@see \phasync\hooked\set_sapi_name()} already keys the SAPI name -- which is why Swerve runs
 * every request in a `\Scope` of its own (see `swerve-modes`' `HttpConnection::serve()`): two
 * concurrent `sapi()` calls in two different scopes are fully independent; calling this again
 * while the current scope already has one running -- without first entering a new `\Scope` -- is
 * nesting, and throws, same as the extension's `sapi()`.
 *
 * Unlike the extension's version (an engine-level intercept, usable from anywhere), this one needs
 * a coroutine to run its writer in ({@see ensureWriter()}): call it from inside
 * `phasync::run()`/`phasync::go()`, never from plain top-level code. Not a native PHP concept
 * either way -- `sapi()` has no meaning outside phasync -- so this is a documented constraint of
 * the userland replacement, not a behavioural deviation from the extension's contract.
 *
 * `$sapi`'s `name()`, `output()` and `send_headers()` are required (used unconditionally);
 * `input()`, `request_info()`, `flush()` and `connection_aborted()` are used only if present.
 *
 * @template T
 *
 * @param \Closure():T $code
 *
 * @return T whatever `$code` returns
 *
 * @throws \Error     if a request is already running in the current `\Scope`
 * @throws \Throwable whatever `$code` throws, after its output is flushed and headers sent
 */
function sapi(\Closure $code, object $sapi): mixed
{
    ensureOutputRouterInstalled();

    $scope = \Scope::getCurrent();
    $table = requestStateTable();
    if (isset($table[$scope])) {
        throw new \Error('phasync\hooked\sapi(): a request is already running in this Scope (nesting is not allowed)');
    }

    $state = new RequestState($sapi);
    $table[$scope] = $state;
    set_sapi_name($scope, $sapi->name());

    try {
        return $code();
    } finally {
        // Layered, not one flat block: a broken ob_start() callback throwing while
        // flushAllLevels()/drainWriter() tear down must not skip the rest of this cleanup --
        // `$scope` (the worker's own, for most of Swerve's requests, not a fresh one per request
        // the way a native SAPI's RSHUTDOWN always gets) would otherwise stay marked as "a request
        // is already running" forever, wedging every later request in it. Confirmed by a test
        // callback that throws from a flush: without this, the next sapi() call in the same
        // Scope throws the nesting Error spuriously.
        try {
            closeSessionAtRequestEnd($state);
        } finally {
            try {
                flushAllLevels($state);
            } finally {
                try {
                    drainWriter($state);
                } finally {
                    set_sapi_name($scope, null);
                    unset($table[$scope]);
                    foreach ($state->tempFiles as $path) {
                        if (\is_file($path)) {
                            \unlink($path);
                        }
                    }
                }
            }
        }
    }
}
