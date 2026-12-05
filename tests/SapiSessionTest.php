<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| In-process, like header()/cookie tests: session_start()/write_close() never need a real echo
| to run correctly (headers are sent through this package's own header()/setcookie() state, and
| the session file I/O is plain, synchronous native file calls -- see SapiOutputTest.php's note
| for why a real echo specifically needs run_sapi_scenario() instead, under Pest).
*/

function sessionFileContent(string $dir): string|false
{
    $files = \glob($dir . '/sess_*');

    return [] === $files ? false : \file_get_contents($files[0]);
}

function sessionFileId(string $dir): string
{
    return \substr(\basename(\glob($dir . '/sess_*')[0]), \strlen('sess_'));
}

test('session_start() creates the file, session_write_close() persists $_SESSION in the "php" format', function () {
    $run = run_session(function () {
        \phasync\hooked\session_start();
        $id = \phasync\hooked\session_id();
        $_SESSION['hits'] = 1;
        $_SESSION['user'] = ['name' => 'frode'];
        \phasync\hooked\session_write_close();

        return $id;
    });

    expect(sessionFileContent($run['dir']))->toBe('hits|i:1;user|a:1:{s:4:"name";s:5:"frode";}');
    expect(sessionFileId($run['dir']))->toBe($run['result']);
});

test('the session is written and closed automatically at request end (RSHUTDOWN), with no explicit write_close()', function () {
    $run = run_session(function () {
        \phasync\hooked\session_start();
        $_SESSION['x'] = 'auto-closed';
    });

    expect(sessionFileContent($run['dir']))->toBe('x|s:11:"auto-closed";');
});

test('the session is written at request end even when $code throws', function () {
    $thrown = null;
    $dir = session_temp_dir();
    $sapi = new SapiDouble();
    phasync::run(function () use ($sapi, $dir, &$thrown) {
        try {
            \phasync\hooked\sapi(function () use ($dir) {
                \phasync\hooked\session_save_path($dir);
                \phasync\hooked\session_start();
                $_SESSION['saved'] = 'before-throw';

                throw new \RuntimeException('boom');
            }, $sapi);
        } catch (\RuntimeException $e) {
            $thrown = $e;
        }
    });

    expect($thrown)->not->toBeNull();
    expect($thrown->getMessage())->toBe('boom');
    expect(sessionFileContent($dir))->toBe('saved|s:12:"before-throw";');
});

test('each of the three serialize_handler formats round-trips through this package itself', function (string $format) {
    $run = run_session(function () use ($format) {
        \phasync\hooked\session_start(['serialize_handler' => $format]);
        $_SESSION = ['a' => 1, 'b' => [1, 2, 3], 'nested' => ['x' => ['y' => 'z']], 'pipe' => 'a|b'];
        \phasync\hooked\session_write_close();
    });

    $id = sessionFileId($run['dir']);
    $sapi = new SapiDouble();
    $result = null;
    phasync::run(function () use ($sapi, $run, $id, $format, &$result) {
        \phasync\hooked\sapi(function () use ($run, $id, $format, &$result) {
            \phasync\hooked\session_save_path($run['dir']);
            \phasync\hooked\session_id($id);
            \phasync\hooked\session_start(['serialize_handler' => $format]);
            $result = $_SESSION;
        }, $sapi);
    });

    expect($result)->toBe(['a' => 1, 'b' => [1, 2, 3], 'nested' => ['x' => ['y' => 'z']], 'pipe' => 'a|b']);
})->with(['php', 'php_serialize', 'php_binary']);

test('interop: a session file written by native PHP is read correctly by this package, for every serializer', function (string $format) {
    $dir = session_temp_dir();
    $data = \serialize(['a' => 1, 'b' => [1, 2, 3], 'c' => 'pipe|char', 'nested' => ['x' => ['y' => 'z']]]);
    nativeRunCli(<<<PHP
        ini_set('session.serialize_handler', '{$format}');
        ini_set('session.use_strict_mode', '0'); // on by default from PHP 8.6: it would refuse the id below
        session_save_path('{$dir}');
        session_id('nativewrote00000000000000000001');
        session_start(['use_cookies' => 0]);
        \$_SESSION = unserialize('{$data}');
        session_write_close();
        PHP);

    $sapi = new SapiDouble();
    $result = null;
    phasync::run(function () use ($sapi, $dir, $format, &$result) {
        \phasync\hooked\sapi(function () use ($dir, $format, &$result) {
            \phasync\hooked\session_save_path($dir);
            \phasync\hooked\session_id('nativewrote00000000000000000001');
            \phasync\hooked\session_start(['serialize_handler' => $format]);
            $result = $_SESSION;
        }, $sapi);
    });

    expect($result)->toBe(\unserialize($data));
})->with(['php', 'php_serialize', 'php_binary']);

test('interop: a session this package writes is read correctly by native PHP, for every serializer', function (string $format) {
    $run = run_session(function () use ($format) {
        \phasync\hooked\session_start(['serialize_handler' => $format]);
        $_SESSION = ['a' => 1, 'b' => [1, 2, 3], 'c' => 'pipe|char', 'nested' => ['x' => ['y' => 'z']]];
        \phasync\hooked\session_write_close();

        return \phasync\hooked\session_id();
    });

    $out = nativeRunCli(<<<PHP
        ini_set('session.serialize_handler', '{$format}');
        session_save_path('{$run['dir']}');
        session_id('{$run['result']}');
        session_start(['use_cookies' => 0]);
        echo serialize(\$_SESSION);
        PHP);

    expect(\unserialize($out))->toBe(['a' => 1, 'b' => [1, 2, 3], 'c' => 'pipe|char', 'nested' => ['x' => ['y' => 'z']]]);
})->with(['php', 'php_serialize', 'php_binary']);

test('two requests on the same session id serialise cooperatively; a different id runs in parallel', function () {
    $out = run_sapi_scenario('session_concurrency');

    expect($out['stderr'])->toBe('');
    // A (long hold) starts first; B (same id) must wait until A closes; C (different id) finishes
    // entirely while A is still holding its lock -- proof other coroutines ran meanwhile.
    expect($out['result']['log'])->toBe([
        'A-before-start', 'A-started',
        'B-before-start',
        'C-before-start', 'C-started', 'C-before-close', 'C-closed',
        'A-before-close', 'A-closed',
        'B-started', 'B-before-close', 'B-closed',
    ]);
    expect($out['result']['sameIdFinalCount'])->toBe(2); // A wrote 1, B read it and incremented
    expect($out['result']['differentIdFinalCount'])->toBe(1);
});

test('$_SESSION never mixes between two interleaving requests with different ids', function () {
    $out = run_sapi_scenario('session_isolation');

    expect($out['stderr'])->toBe('');
    expect($out['result'])->toBe(['A' => ['who' => 'A'], 'B' => ['who' => 'B']]);
});

test('session_regenerate_id(false) keeps $_SESSION, writes the old id\'s file, and uses a new id', function () {
    $run = run_session(function () {
        \phasync\hooked\session_start();
        $oldId = \phasync\hooked\session_id();
        $_SESSION['kept'] = 'yes';
        \phasync\hooked\session_regenerate_id(false);
        $newId = \phasync\hooked\session_id();
        \phasync\hooked\session_write_close();

        return [$oldId, $newId];
    });

    [$oldId, $newId] = $run['result'];
    expect($newId)->not->toBe($oldId);
    expect(\file_get_contents("{$run['dir']}/sess_{$oldId}"))->toBe('kept|s:3:"yes";');
    expect(\file_get_contents("{$run['dir']}/sess_{$newId}"))->toBe('kept|s:3:"yes";');
});

test('session_regenerate_id(true) deletes the old id\'s file', function () {
    $run = run_session(function () {
        \phasync\hooked\session_start();
        $oldId = \phasync\hooked\session_id();
        $_SESSION['x'] = 1;
        \phasync\hooked\session_regenerate_id(true);

        return $oldId;
    });

    expect(\is_file("{$run['dir']}/sess_{$run['result']}"))->toBeFalse();
});

test('session_destroy() removes the file and resets $_SESSION/status', function () {
    $run = run_session(function () {
        \phasync\hooked\session_start();
        $id = \phasync\hooked\session_id();
        $_SESSION['x'] = 1;
        $destroyed = \phasync\hooked\session_destroy();

        return [$id, $destroyed, \phasync\hooked\session_status(), $_SESSION];
    });

    [$id, $destroyed, $status, $sessionAfter] = $run['result'];
    expect($destroyed)->toBeTrue();
    expect($status)->toBe(\PHP_SESSION_NONE);
    expect($sessionAfter)->toBe([]);
    expect(\is_file("{$run['dir']}/sess_{$id}"))->toBeFalse();
});

test('session.use_strict_mode rejects an unknown id from the cookie: a fresh one is used instead', function () {
    $run = run_session(function () {
        \phasync\hooked\session_start(['use_strict_mode' => true]);

        return \phasync\hooked\session_id();
    }, [], 'unknownidnoonehaseverused00000001');

    expect($run['result'])->not->toBe('unknownidnoonehaseverused00000001');
    expect(\is_file("{$run['dir']}/sess_unknownidnoonehaseverused00000001"))->toBeFalse();
});

test('session.use_strict_mode accepts a known id from the cookie', function () {
    $first = run_session(function () {
        \phasync\hooked\session_start();
        $_SESSION['x'] = 1;
        \phasync\hooked\session_write_close();

        return \phasync\hooked\session_id();
    });

    $second = run_session(function () {
        \phasync\hooked\session_start(['use_strict_mode' => true]);

        return [\phasync\hooked\session_id(), $_SESSION];
    }, [], $first['result']);
    // run_session() points at a *new* temp dir by default; reuse the first one instead.
    $sapi = new SapiDouble();
    $_COOKIE['PHPSESSID'] = $first['result'];
    $result = null;
    phasync::run(function () use ($sapi, $first, &$result) {
        \phasync\hooked\sapi(function () use ($first, &$result) {
            \phasync\hooked\session_save_path($first['dir']);
            \phasync\hooked\session_start(['use_strict_mode' => true]);
            $result = [\phasync\hooked\session_id(), $_SESSION];
        }, $sapi);
    });
    unset($_COOKIE['PHPSESSID']);

    expect($result[0])->toBe($first['result']);
    expect($result[1])->toBe(['x' => 1]);
});

test('a custom SessionHandlerInterface is called exactly like PHP calls one', function () {
    $calls = [];
    $handler = new class($calls) implements \SessionHandlerInterface {
        public array $store = [];

        public function __construct(private array &$calls)
        {
        }

        public function open($path, $name): bool
        {
            $this->calls[] = "open({$path},{$name})";

            return true;
        }

        public function close(): bool
        {
            $this->calls[] = 'close()';

            return true;
        }

        public function read($id): string
        {
            $this->calls[] = "read({$id})";

            return $this->store[$id] ?? '';
        }

        public function write($id, $data): bool
        {
            $this->calls[] = "write({$id})";
            $this->store[$id] = $data;

            return true;
        }

        public function destroy($id): bool
        {
            $this->calls[] = "destroy({$id})";
            unset($this->store[$id]);

            return true;
        }

        // PHP 8.6 warns about a handler without these three (required from 9.0); this test never needs them
        public function create_sid(): string
        {
            $this->calls[] = 'create_sid()';

            return 'unused';
        }

        public function validateId($id): bool
        {
            return true;
        }

        public function updateTimestamp($id, $data): bool
        {
            return true;
        }

        public function gc($max): int
        {
            $this->calls[] = 'gc()';

            return 0;
        }
    };

    $sapi = new SapiDouble();
    $result = null;
    phasync::run(function () use ($sapi, $handler, &$result) {
        \phasync\hooked\sapi(function () use ($handler, &$result) {
            \phasync\hooked\session_save_path('/example/save/path');
            \phasync\hooked\session_set_save_handler($handler, false);
            \phasync\hooked\session_id('customhandlerid00000000000000001');
            \phasync\hooked\session_start();
            $_SESSION['via'] = 'custom-handler';
            \phasync\hooked\session_write_close();
            $result = $handler->store['customhandlerid00000000000000001'] ?? null;
        }, $sapi);
    });

    expect($result)->toBe('via|s:14:"custom-handler";');
    expect($calls)->toBe([
        'open(/example/save/path,PHPSESSID)',
        'read(customhandlerid00000000000000001)',
        'write(customhandlerid00000000000000001)',
        'close()',
    ]);
});

test("session cookie headers match native PHP's own, byte for byte", function () {
    // strict mode (on by default from PHP 8.6) would replace the unknown id on both sides
    $native = native_session_response(<<<'PHP'
        ini_set('session.use_strict_mode', '0');
        session_save_path(sys_get_temp_dir());
        session_id('cookiecomparetest00000000000001');
        session_set_cookie_params(['lifetime' => 3600, 'path' => '/app', 'domain' => 'example.com', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
        session_start();
        PHP);

    $strict = \ini_set('session.use_strict_mode', '0');
    $run = run_session(function () {
        \phasync\hooked\session_id('cookiecomparetest00000000000001');
        \phasync\hooked\session_set_cookie_params(['lifetime' => 3600, 'path' => '/app', 'domain' => 'example.com', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
        \phasync\hooked\session_start();
    });
    \ini_set('session.use_strict_mode', (string) $strict);

    $nativeCookie = \array_values(\array_filter($native['headers'], static fn ($h) => \str_starts_with($h, 'Set-Cookie:')))[0];
    $oursCookie = $run['sapi']->headersSent[0][2][0];
    // Both carry an "expires=Fri, 23 Oct ... GMT" computed from time(): mask it out, since the
    // two processes' time() calls are a few ms apart and could even cross a second boundary.
    $mask = static fn (string $s): string => \preg_replace('/expires=[^;]+/', 'expires=X', $s);
    expect($mask($oursCookie))->toBe($mask($nativeCookie));

    \is_file($f = \sys_get_temp_dir() . '/sess_cookiecomparetest00000000000001') && \unlink($f);
});

test('strict mode refuses an unknown id given to session_id(), as native PHP does', function () {
    // hooked only checked ids from the cookie; PHP 8.6 turns strict mode on by default
    $strict = \ini_set('session.use_strict_mode', '1');
    $run = run_session(function () {
        \phasync\hooked\session_id('strictunknown000000000000000001');
        \phasync\hooked\session_start();

        return \phasync\hooked\session_id();
    });
    \ini_set('session.use_strict_mode', (string) $strict);

    expect($run['result'])->not->toBe('strictunknown000000000000000001')->toMatch('/^[0-9a-v]{26,}$/i');
});

test("the cache limiter headers match native PHP's own, byte for byte, for every limiter", function (string $limiter) {
    $native = native_session_response(<<<PHP
        session_save_path(sys_get_temp_dir());
        session_id('cachelimitertest0000000000000001');
        session_cache_limiter('{$limiter}');
        session_start(['use_cookies' => 0]);
        PHP);

    $run = run_session(function () use ($limiter) {
        \phasync\hooked\session_id('cachelimitertest0000000000000001');
        \phasync\hooked\session_start(['cache_limiter' => $limiter, 'use_cookies' => false]);
    });

    // Last-Modified (native's private/private_no_expire/public stat the *running script's own
    // file*, confirmed in ext/session/session.c's last_modified()) is excluded: a documented
    // deviation (README) -- this package's $sapi contract has no script path to stat.
    $strip = static fn (array $lines): array => \array_values(\array_filter($lines, static fn ($h) => !\preg_match('/^(Host|Date|Connection|X-Powered-By|Content-type|Last-Modified):/i', $h)));
    $mask = static fn (array $lines): array => \array_map(static fn ($h) => \preg_replace('/Expires: .*/', 'Expires: X', $h), $lines);

    expect($mask($strip($run['sapi']->headersSent[0][2])))->toBe($mask($strip($native['headers'])));

    \is_file($f = \sys_get_temp_dir() . '/sess_cachelimitertest0000000000000001') && \unlink($f);
})->with(['nocache', 'private', 'private_no_expire', 'public']);

test('outside a request, every session_* function is native and untouched', function () {
    expect(\phasync\hooked\session_status())->toBe(\session_status());
    expect(\phasync\hooked\session_name())->toBe(\session_name());
});
