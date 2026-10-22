<?php

use function phasync\hooked\php_sapi;
use function phasync\hooked\php_sapi_name;
use function phasync\hooked\set_sapi_name;

test('with no scope override set, reports the real PHP_SAPI', function () {
    expect(php_sapi())->toBe(\PHP_SAPI);
    expect(php_sapi_name())->toBe(\PHP_SAPI);
});

test('reports the set name while its scope is current', function () {
    $scope = new \Scope();
    set_sapi_name($scope, 'swerve');

    $seen = $scope->run(fn () => php_sapi());

    expect($seen)->toBe('swerve');
});

test('php_sapi_name() matches php_sapi()', function () {
    $scope = new \Scope();
    set_sapi_name($scope, 'swerve');

    expect($scope->run(fn () => php_sapi_name()))->toBe('swerve');
});

test('the override only applies while its scope is the current one', function () {
    $scope = new \Scope();
    set_sapi_name($scope, 'swerve');

    expect(php_sapi())->toBe(\PHP_SAPI); // not current yet
    $scope->run(fn () => php_sapi());     // runs and returns
    expect(php_sapi())->toBe(\PHP_SAPI); // current again after run() returns
});

test('set_sapi_name(null) clears a previously set override', function () {
    $scope = new \Scope();
    set_sapi_name($scope, 'swerve');
    set_sapi_name($scope, null);

    expect($scope->run(fn () => php_sapi()))->toBe(\PHP_SAPI);
});

test('two scopes keep independent overrides', function () {
    $a = new \Scope();
    $b = new \Scope();
    set_sapi_name($a, 'alpha');
    set_sapi_name($b, 'beta');

    expect($a->run(fn () => php_sapi()))->toBe('alpha');
    expect($b->run(fn () => php_sapi()))->toBe('beta');
});

test('nested scopes: the innermost current one wins, the outer one applies again after', function () {
    $outer = new \Scope();
    $inner = new \Scope();
    set_sapi_name($outer, 'outer-name');
    set_sapi_name($inner, 'inner-name');

    $seen = $outer->run(function () use ($inner) {
        $before = php_sapi();
        $nested = $inner->run(fn () => php_sapi());
        $after = php_sapi();

        return [$before, $nested, $after];
    });

    expect($seen)->toBe(['outer-name', 'inner-name', 'outer-name']);
});

test('a coroutine started while a request scope is current still sees that scope', function () {
    $scope = new \Scope();
    set_sapi_name($scope, 'coro-swerve');

    $seen = $scope->run(function () {
        $result = null;
        phasync::run(function () use (&$result) {
            phasync::go(function () use (&$result) {
                $result = php_sapi();
            });
        });

        return $result;
    });

    expect($seen)->toBe('coro-swerve');
});

test('a coroutine started outside any request scope still sees the real PHP_SAPI', function () {
    $result = null;
    phasync::run(function () use (&$result) {
        $result = php_sapi();
    });

    expect($result)->toBe(\PHP_SAPI);
});
