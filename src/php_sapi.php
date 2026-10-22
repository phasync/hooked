<?php

namespace phasync\hooked;

/**
 * Cooperative replacements for the {@see PHP_SAPI} constant and {@see \php_sapi_name()}.
 *
 * Deciding "which SAPI name applies right now" is not phasync\hooked's own business -- unlike
 * every other replacement in this package, nothing here waits on anything. It is the *host*
 * running requests without the phasync extension (Swerve, say) that knows which `\Scope`
 * (phasync's per-request scope; {@see \Scope::getCurrent()}; a request runs in a `\Scope` of its
 * own) belongs to a request and what its SAPI name should be, and tells this package once per
 * request with {@see set_sapi_name()}. Translated code that reads `PHP_SAPI` while that scope is
 * current -- including from inside a coroutine started with `phasync::run()`/`phasync::go()`
 * while the scope is current, since those nest inside it -- sees that name; everything else
 * (while the application boots, in a background coroutine outside any request) sees the real
 * `PHP_SAPI`, same as without this package at all.
 */

/**
 * The per-\Scope SAPI name overrides set by {@see set_sapi_name()}. A \Scope with no entry here
 * is not specially handled: {@see php_sapi()} falls back to the real PHP_SAPI. The map holds its
 * keys weakly, so an override is forgotten the moment its \Scope is destroyed -- never kept alive
 * by this table.
 *
 * @return \WeakMap<\Scope,string>
 */
function sapiNameTable(): \WeakMap
{
    static $table = null;

    return $table ??= new \WeakMap();
}

/**
 * Sets the SAPI name {@see php_sapi()} and {@see php_sapi_name()} report while `$scope` is the
 * current `\Scope` ({@see \Scope::getCurrent()}), or clears it when `$name` is `null`. The host
 * calls this once per request, with that request's own `\Scope` and its SAPI name (`'swerve'`,
 * say); it is never called for code that is not a request (the application's own boot code, a
 * background coroutine outside any request), which must keep seeing the real `PHP_SAPI`.
 */
function set_sapi_name(\Scope $scope, ?string $name): void
{
    $table = sapiNameTable();
    if (null === $name) {
        unset($table[$scope]);
    } else {
        $table[$scope] = $name;
    }
}

/**
 * Cooperative replacement for the {@see PHP_SAPI} constant, mapped by phasync-babel (constants
 * cannot be hooked directly, only a function called in their place): the SAPI name
 * {@see set_sapi_name()} set for the current `\Scope`, else the real `PHP_SAPI`.
 */
function php_sapi(): string
{
    return sapiNameTable()[\Scope::getCurrent()] ?? \PHP_SAPI;
}

/**
 * Cooperative replacement for {@see \php_sapi_name()}: exactly {@see php_sapi()}, the same way
 * the real `php_sapi_name()` always equals the real `PHP_SAPI`.
 */
function php_sapi_name(): string
{
    return php_sapi();
}
