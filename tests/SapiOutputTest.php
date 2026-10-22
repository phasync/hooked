<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| In-process (no echo inside sapi()) vs. subprocess scenarios
|--------------------------------------------------------------------------
|
| A test that never echoes anything inside sapi()'s $code is safe to run in-process: headers are
| still sent (sapi()'s own end-of-request fallback, see RequestState::$headersSent / sapi.php's
| `finally`, calls $sapi->send_headers() directly, with no dependency on PHP's real output stack at
| all). A test that needs to see what the *client* received from a real `echo`/`print`/inline HTML
| statement must run as its own process (`run_sapi_scenario()`, see Pest.php and
| `fixtures/sapi_harness.php`'s own docblock for why): PHPUnit/Pest wraps every test in its own real
| output buffer, confirmed empirically to sit *above* sapi()'s router and not cascade its content
| down on every write the way the router's own chunk_size=1 does for a request -- so real output
| produced inside an ordinary Pest test never reaches the router (and so never reaches `$sapi`) in
| time to observe, or at all.
*/

test('echo, print, inline HTML, printf and var_dump all reach the client', function () {
    $out = run_sapi_scenario('basic_output');

    expect($out['stderr'])->toBe('');
    expect($out['result']['output'])->toContain('echo-ed print-ed printf-ed');
    expect($out['result']['output'])->toContain('string(6) "dumped"');
    expect($out['result']['output'])->toContain('<p>inline html</p>');
});

test('output outside any sapi() request is untouched by the router', function () {
    phasync::run(function () {
        \ob_start();
        echo 'captured locally';
        $captured = \ob_get_clean();
        expect($captured)->toBe('captured locally');
    });
});

test('send_headers() is called exactly once, and before the first byte', function () {
    $out = run_sapi_scenario('headers_once_before_first_byte');

    expect($out['stderr'])->toBe('');
    expect($out['result']['headersSent'])->toHaveCount(1);
    expect($out['result']['output'])->toBe('firstsecond');
});

test('a request with no output at all still sends a response head once', function () {
    $sapi = new SapiDouble();
    phasync::run(function () use ($sapi) {
        \phasync\hooked\sapi(function () {
            // produces no output
        }, $sapi);
    });

    expect($sapi->headersSent)->toHaveCount(1);
    expect($sapi->headersSent[0][0])->toBe(200);
});

test('nesting sapi() throws an Error', function () {
    $sapi = new SapiDouble();
    $outer = new SapiDouble();
    $threw = null;
    phasync::run(function () use ($sapi, $outer, &$threw) {
        \phasync\hooked\sapi(function () use ($sapi, &$threw) {
            try {
                \phasync\hooked\sapi(function () {}, $sapi);
            } catch (\Error $e) {
                $threw = $e;
            }
        }, $outer);
    });

    expect($threw)->toBeInstanceOf(\Error::class);
});

test('two independent Scopes may each run their own sapi() call, even nested', function () {
    $out = run_sapi_scenario('two_scopes_nested');

    expect($out['stderr'])->toBe('');
    expect($out['result']['outer'])->toBe('outer-before  outer-after');
    expect($out['result']['inner'])->toBe('inner');
});

test('an exception from $code propagates, after output already written is flushed', function () {
    $out = run_sapi_scenario('exception_propagates');

    expect($out['stderr'])->toBe('');
    expect($out['result']['message'])->toBe('boom');
    expect($out['result']['output'])->toBe('before-throw');
    expect($out['result']['headersSent'])->toHaveCount(1);
});

test('the request\'s PHP_SAPI is the name given by $sapi->name(), and reverts after', function () {
    $sapi = new SapiDouble(sapiName: 'my-test-sapi');
    $before = \phasync\hooked\php_sapi_name();
    $inside = null;
    phasync::run(function () use ($sapi, &$inside) {
        \phasync\hooked\sapi(function () use (&$inside) {
            $inside = \phasync\hooked\php_sapi_name();
        }, $sapi);
    });
    $after = \phasync\hooked\php_sapi_name();

    expect($before)->toBe(\PHP_SAPI);
    expect($inside)->toBe('my-test-sapi');
    expect($after)->toBe(\PHP_SAPI);
});

test('a request that actually writes anything needs a coroutine (phasync::go() requires one)', function () {
    $out = run_sapi_scenario('requires_coroutine');

    expect($out['result']['exceptionClass'])->toBe(\LogicException::class);
    // Confirmed native PHP behaviour: a real output handler that throws does not silently
    // swallow the bytes it was given -- they fall through to the real destination instead. Since
    // ensureWriter()'s phasync::go() throws from inside the router here, the one byte already in
    // flight for this call leaks past it -- a documented consequence of calling sapi() outside a
    // coroutine, not a defect in this test.
    expect($out['leaked'])->toBe('x');
});
