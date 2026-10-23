<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| In-process: none of these tests need a real echo to reach the client
|--------------------------------------------------------------------------
|
| sapi()'s own end-of-request fallback (RequestState::$headersSent / sapi.php's `finally`) sends
| headers directly, with no dependency on PHP's real output stack, whenever $code never actually
| echoes anything -- which every test below arranges, specifically so these can run in-process
| (see SapiOutputTest.php's own top-of-file note for why a real echo cannot, under Pest).
*/

function run_headers_with_info(array $requestInfo, \Closure $code): SapiDouble
{
    $sapi = new SapiDouble(requestInfo: $requestInfo);
    \phasync::run(function () use ($sapi, $code) {
        \phasync\hooked\sapi($code, $sapi);
    });

    return $sapi;
}

function run_headers(\Closure $code): SapiDouble
{
    $sapi = new SapiDouble();
    \phasync::run(function () use ($sapi, $code) {
        \phasync\hooked\sapi($code, $sapi);
    });

    return $sapi;
}

test('header() replace semantics: default replaces by name, false adds alongside', function () {
    $sapi = run_headers(function () {
        \phasync\hooked\header('X-Foo: 1');
        \phasync\hooked\header('X-Foo: 2'); // replace: true (default): removes "X-Foo: 1"
        \phasync\hooked\header('X-Foo: 3', false); // replace: false: "X-Foo: 2" stays too
    });

    expect($sapi->headersSent[0][2])->toBe(['X-Foo: 2', 'X-Foo: 3', 'Content-type: text/html; charset=UTF-8']);
});

test('header() replace is case-insensitive on the header name', function () {
    $sapi = run_headers(function () {
        \phasync\hooked\header('Content-Type: text/plain');
        \phasync\hooked\header('CONTENT-TYPE: application/json');
    });

    expect($sapi->headersSent[0][2])->toBe(['CONTENT-TYPE: application/json']);
});

test("header('HTTP/1.1 ...') sets the status and keeps the full original line", function () {
    $sapi = run_headers(function () {
        \phasync\hooked\header("HTTP/1.1 418 I'm a teapot");
    });

    expect($sapi->headersSent[0][0])->toBe(418);
    expect($sapi->headersSent[0][1])->toBe("HTTP/1.1 418 I'm a teapot");
});

test("header('Location: ...') implies a 302 when no status was set", function () {
    $sapi = run_headers(function () {
        \phasync\hooked\header('Location: /elsewhere');
    });

    expect($sapi->headersSent[0][0])->toBe(302);
});

test("header('Location: ...') implies 303 for a non-GET/HEAD request over HTTP/1.1 (confirmed native)", function () {
    $sapi = run_headers_with_info(['method' => 'POST', 'protocol' => '1.1'], function () {
        \phasync\hooked\header('Location: /elsewhere');
    });

    expect($sapi->headersSent[0][0])->toBe(303);
});

test("header('Location: ...') stays 302 over HTTP/1.0, even for a non-GET/HEAD request", function () {
    $sapi = run_headers_with_info(['method' => 'POST', 'protocol' => '1.0'], function () {
        \phasync\hooked\header('Location: /elsewhere');
    });

    expect($sapi->headersSent[0][0])->toBe(302);
});

test("header('Location: ...') stays 302 for GET/HEAD, even over HTTP/1.1", function () {
    $sapiGet = run_headers_with_info(['method' => 'GET', 'protocol' => '1.1'], function () {
        \phasync\hooked\header('Location: /elsewhere');
    });
    $sapiHead = run_headers_with_info(['method' => 'HEAD', 'protocol' => '1.1'], function () {
        \phasync\hooked\header('Location: /elsewhere');
    });

    expect($sapiGet->headersSent[0][0])->toBe(302);
    expect($sapiHead->headersSent[0][0])->toBe(302);
});

test("header('Location: ...') stays 302 when the protocol is absent from request_info()", function () {
    $sapi = run_headers_with_info(['method' => 'POST'], function () {
        \phasync\hooked\header('Location: /elsewhere');
    });

    expect($sapi->headersSent[0][0])->toBe(302);
});

test("header('Location: ...') does not override an explicitly set 3xx/201 status", function () {
    $sapi = run_headers(function () {
        \phasync\hooked\header('HTTP/1.1 201 Created');
        \phasync\hooked\header('Location: /new-thing');
    });

    expect($sapi->headersSent[0][0])->toBe(201);
});

test('an explicit $response_code argument always wins last', function () {
    $sapi = run_headers(function () {
        \phasync\hooked\header('Location: /elsewhere', true, 307);
    });

    expect($sapi->headersSent[0][0])->toBe(307);
});

test("header('WWW-Authenticate: ...') implies 401", function () {
    $sapi = run_headers(function () {
        \phasync\hooked\header('WWW-Authenticate: Basic realm="x"');
    });

    expect($sapi->headersSent[0][0])->toBe(401);
});

test('header_remove() removes one header by name, case-insensitively', function () {
    $sapi = run_headers(function () {
        \phasync\hooked\header('X-Foo: 1');
        \phasync\hooked\header('X-Bar: 1', false);
        \phasync\hooked\header_remove('x-foo');
    });

    expect($sapi->headersSent[0][2])->toBe(['X-Bar: 1', 'Content-type: text/html; charset=UTF-8']);
});

test('header_remove() with no argument removes every header', function () {
    $sapi = run_headers(function () {
        \phasync\hooked\header('X-Foo: 1');
        \phasync\hooked\header('X-Bar: 1', false);
        \phasync\hooked\header_remove();
    });

    expect($sapi->headersSent[0][2])->toBe(['Content-type: text/html; charset=UTF-8']);
});

test('headers_list() reflects what header() queued, before the request ends', function () {
    $list = null;
    run_headers(function () use (&$list) {
        \phasync\hooked\header('X-Foo: 1');
        $list = \phasync\hooked\headers_list();
    });

    expect($list)->toBe(['X-Foo: 1']);
});

test('headers_sent() is false while $code runs, even after header(), with no output yet', function () {
    $sent = null;
    run_headers(function () use (&$sent) {
        \phasync\hooked\header('X-Foo: 1');
        $sent = \phasync\hooked\headers_sent();
    });

    expect($sent)->toBeFalse();
});

test('http_response_code(): unset reports false, set reports the code, and returns the old one', function () {
    $results = [];
    run_headers(function () use (&$results) {
        $results[] = \phasync\hooked\http_response_code();
        $results[] = \phasync\hooked\http_response_code(201);
        $results[] = \phasync\hooked\http_response_code();
        $results[] = \phasync\hooked\http_response_code(404);
    });

    expect($results)->toBe([false, true, 201, 201]);
});

test('header_register_callback() runs its one-shot callback right before headers are sent', function () {
    $ran = false;
    $sapi = run_headers(function () use (&$ran) {
        \phasync\hooked\header_register_callback(function () use (&$ran) {
            $ran = true;
            \phasync\hooked\header('X-From-Callback: 1');
        });
    });

    expect($ran)->toBeTrue();
    expect($sapi->headersSent[0][2])->toContain('X-From-Callback: 1');
});

test('setcookie() matches native byte for byte (confirmed against php -S): full options', function () {
    $sapi = run_headers(function () {
        \phasync\hooked\setcookie('name', 'val ue;x', [
            'expires' => 1793141547,
            'path' => '/p',
            'domain' => 'example.com',
            'secure' => true,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    });

    $line = $sapi->headersSent[0][2][0];
    expect($line)->toStartWith('Set-Cookie: name=val%20ue%3Bx; expires=');
    expect($line)->toContain('; Max-Age=');
    expect($line)->toEndWith('; path=/p; domain=example.com; secure; HttpOnly; SameSite=Lax');
});

test('setcookie() with an empty value sends the confirmed native "deleted" format', function () {
    $sapi = run_headers(function () {
        \phasync\hooked\setcookie('empty', '');
    });

    expect($sapi->headersSent[0][2][0])->toBe('Set-Cookie: empty=deleted; expires=Thu, 01 Jan 1970 00:00:01 GMT; Max-Age=0');
});

test('setrawcookie() does not url-encode the value, and rejects one that needs it', function () {
    $sapi = run_headers(function () {
        \phasync\hooked\setrawcookie('raw', 'a-b');
    });

    expect($sapi->headersSent[0][2][0])->toBe('Set-Cookie: raw=a-b');

    expect(fn () => run_headers(function () {
        \phasync\hooked\setrawcookie('raw', 'a b');
    }))->toThrow(\ValueError::class);
});

test('setcookie() rejects an illegal name', function () {
    expect(fn () => run_headers(function () {
        \phasync\hooked\setcookie('a=b', 'x');
    }))->toThrow(\ValueError::class);
});

test('flush() sends the response head even with nothing buffered yet (confirmed against php -S)', function () {
    \set_error_handler(static fn (): bool => true, \E_USER_WARNING); // the expected "already sent" warning
    try {
        $sapi = run_headers(function () {
            \phasync\hooked\header('X-Before-Flush: 1');
            \phasync\hooked\flush();
            \phasync\hooked\header('X-After-Flush: 1'); // too late: headers already sent
        });
    } finally {
        \restore_error_handler();
    }

    expect($sapi->headersSent)->toHaveCount(1);
    expect($sapi->headersSent[0][2])->toBe(['X-Before-Flush: 1', 'Content-type: text/html; charset=UTF-8']);
    expect($sapi->flushCount)->toBe(1);
});

test('outside a request, header functions are native and untouched', function () {
    expect(\phasync\hooked\http_response_code())->toBe(\http_response_code());
});

test("headers_sent() reports the echo statement's own file and line, best-effort", function () {
    $out = run_sapi_scenario('headers_sent_location');

    expect($out['stderr'])->toBe('');
    expect($out['result']['sent'])->toBeTrue();
    expect($out['result']['file'])->toBe($out['result']['thisFile']);
    expect($out['result']['line'])->toBe(7); // the `echo 'x';` line in the scenario file
});
