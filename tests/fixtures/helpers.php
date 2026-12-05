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

/** A fresh, empty session save_path directory; tracked for cleanup by `session_temp_dir_cleanup()`. */
function session_temp_dir(): string
{
    $dir = \sys_get_temp_dir() . '/phasync_hooked_session_' . \bin2hex(\random_bytes(6));
    \mkdir($dir);
    $GLOBALS['session_temp_dirs'][] = $dir;

    return $dir;
}

function session_temp_dir_cleanup(): void
{
    foreach ($GLOBALS['session_temp_dirs'] ?? [] as $dir) {
        foreach (\glob($dir . '/*') ?: [] as $file) {
            @\unlink($file);
        }
        @\rmdir($dir);
    }
    $GLOBALS['session_temp_dirs'] = [];
}

/**
 * Runs `$code` as a request with a session backend pointed at a fresh temp dir (removed after
 * the test), and returns the {@see SapiDouble} (for `headersSent`/`drain()`) alongside whatever
 * `$code` returned.
 *
 * @return array{sapi: SapiDouble, dir: string, result: mixed}
 */
function run_session(\Closure $code, array $requestInfo = [], ?string $cookie = null): array
{
    $dir = session_temp_dir();
    $sapi = new SapiDouble(requestInfo: $requestInfo);
    $result = null;
    \phasync::run(function () use ($sapi, $dir, $code, $cookie, &$result) {
        \phasync\hooked\sapi(function () use ($dir, $code, $cookie, &$result) {
            \phasync\hooked\session_save_path($dir);
            if (null !== $cookie) {
                $_COOKIE['PHPSESSID'] = $cookie;
            }
            $result = $code();
        }, $sapi);
    });

    return ['sapi' => $sapi, 'dir' => $dir, 'result' => $result];
}

/**
 * Runs `$phpCode` (no `<?php` tag) as its own `php -r` process and returns its stdout. Used for
 * native session file interop checks that don't need real headers (those need
 * {@see native_session_response()} instead, since the CLI SAPI drops every header): `$phpCode`
 * must not produce any output before whatever `session_*` calls it makes, or native PHP's own
 * "headers already sent" guard (confirmed in this package's README to trigger on *any* output,
 * not just a real header send) would reject them.
 */
function nativeRunCli(string $phpCode): string
{
    $process = \proc_open(
        [\PHP_BINARY, '-r', $phpCode],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    $out = \stream_get_contents($pipes[1]);
    $err = \stream_get_contents($pipes[2]);
    \fclose($pipes[1]);
    \fclose($pipes[2]);
    $code = \proc_close($process);
    if (0 !== $code) {
        throw new \RuntimeException("nativeRunCli() exited with {$code}:\n{$err}\n{$phpCode}");
    }

    return $out;
}

/**
 * Runs `$phpCode` (a request script body, no `<?php` tag) under a real `php -S` server (the CLI
 * SAPI drops every header silently -- confirmed in this package's own README -- so native
 * session cookie/cache-limiter headers can only be compared this way, the same technique Phase 1
 * used for `setcookie()`), and returns the response headers as raw "Name: value" lines, in order,
 * plus the body. Starts and stops the server by PID, nothing left running.
 */
function native_session_response(string $phpCode): array
{
    $dir = session_temp_dir();
    \file_put_contents($dir . '/index.php', "<?php\n" . $phpCode);
    $port = 20000 + \random_int(0, 9999);
    // in a process group of its own, listed for the reaper (tests/Pest.php) until it is stopped
    $process = \proc_open(
        ['setsid', \PHP_BINARY, '-S', "127.0.0.1:{$port}", '-t', $dir],
        [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
    );
    $status = \proc_get_status($process);
    $pid = $status['pid'];
    \file_put_contents($GLOBALS['hooked_reaper_list'], "{$pid}\n");
    \set_error_handler(static fn (): bool => true); // the server isn't listening yet on early polls
    try {
        $deadline = \microtime(true) + 3.0;
        $fp = false;
        while (\microtime(true) < $deadline) {
            $fp = \fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if (false !== $fp) {
                break;
            }
            \usleep(20_000);
        }
        if (false === $fp) {
            throw new \RuntimeException("native_session_response(): php -S never became ready on {$port}");
        }
    } finally {
        \restore_error_handler();
    }
    try {
        \fwrite($fp, "GET /index.php HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\nConnection: close\r\n\r\n");
        $raw = '';
        while (!\feof($fp)) {
            $raw .= \fread($fp, 65536);
        }
        \fclose($fp);
    } finally {
        \posix_kill(-$pid, \SIGKILL);
        \proc_close($process);
        \file_put_contents($GLOBALS['hooked_reaper_list'], '');
    }
    [$head, $body] = \explode("\r\n\r\n", $raw, 2) + [1 => ''];
    $lines = \explode("\r\n", $head);
    \array_shift($lines); // the "HTTP/1.1 200 OK" status line

    return ['headers' => $lines, 'body' => $body];
}
