<?php

namespace phasync\hooked;

/**
 * Internal plumbing for the `session_*` replacements ({@see \phasync\hooked\sapi()}'s per-request
 * sessions, matching ext-phasync's: "A request's session is written and closed the way RSHUTDOWN
 * would when it returns or throws; two requests on the same session id serialise on the files
 * handler's lock cooperatively instead of blocking the worker").
 *
 * @internal
 */

/**
 * Everything one request's session is: attached to {@see RequestState::$session}, `null` until
 * `session_start()` actually runs. Mirrors the subset of `session.*` ini directives a session
 * actually needs, resolved once at `session_start()` (native re-reads `session.*` ini values at
 * that same moment, not at request boot, so this matches).
 *
 * @internal
 */
final class SessionState
{
    public string $id = '';
    public string $name = 'PHPSESSID';
    public int $status = \PHP_SESSION_NONE;

    /** @var array{save_path: string, serialize_handler: string, use_strict_mode: bool, use_cookies: bool, use_only_cookies: bool, cache_limiter: string, cache_expire: int, gc_probability: int, gc_divisor: int, gc_maxlifetime: int, lazy_write: bool, read_and_close: bool} */
    public array $options = [];

    /** @var array{lifetime: int, path: string, domain: string, secure: bool, httponly: bool, samesite: string, partitioned: bool} */
    public array $cookieParams = [];

    public ?SessionBackend $backend = null;

    /** Whether to write-close automatically at request end (`session_set_save_handler()`'s own `$register_shutdown`, default true). */
    public bool $registerShutdown = true;

    /** The exact bytes read at open, for `session.lazy_write`'s dirty check at close. */
    public ?string $rawAtOpen = null;

    /** Whether `session_start()` has already sent the cookie this request (sent once, like native). */
    public bool $cookieSent = false;
}

/**
 * The contract every session backend (the default files one, or a custom
 * `\SessionHandlerInterface`/callables one) is adapted to -- loosely `ext/session/php_session.h`'s
 * `ps_module`, minus everything specific to the engine's own global module state.
 *
 * @internal
 */
interface SessionBackend
{
    public function open(string $savePath, string $name): bool;

    public function read(string $id): string|false;

    public function write(string $id, string $data): bool;

    public function close(): bool;

    public function destroy(string $id): bool;

    /** @return int|false the number of removed sessions, or `false`/`-1` when not supported */
    public function gc(int $maxLifetime): int|false;

    /** `true` when `$id` names a session this backend already has (`session.use_strict_mode`). */
    public function validateId(string $id): bool;

    public function updateTimestamp(string $id, string $data): bool;

    /** A freshly generated id this backend has no collision with yet, best-effort. */
    public function createId(): string;
}

/**
 * The default `'files'` backend, on-disk compatible with native PHP (confirmed empirically,
 * `ext/session/mod_files.c`): `save_path`'s `N;MODE;PATH` form ({@see parseSavePath()}), file name
 * `sess_<id>` under `N` levels of one-character subdirectories taken from the id itself (never
 * created by this package, same as native -- an operator-managed sharding scheme), and a
 * blocking exclusive `flock()` held on the open file descriptor from `open()`/`read()` (session
 * start) to `write()`/`close()` (session end) -- `phasync\hooked\flock()` makes the wait
 * cooperative: a second request on the same id waits as a coroutine, other coroutines run
 * meanwhile, exactly the contract's "serialise ... cooperatively instead of blocking the worker".
 *
 * @internal
 */
final class FilesSessionBackend implements SessionBackend
{
    private string $basedir = '';
    private int $dirDepth = 0;
    private int $fileMode = 0o600;

    /** @var resource|null the open, locked file descriptor; null before open()/after close() */
    private $fd = null;

    private int $sizeAtOpen = 0;

    public function open(string $savePath, string $name): bool
    {
        [$this->dirDepth, $this->fileMode, $this->basedir] = parseSavePath($savePath);

        return true;
    }

    public function read(string $id): string|false
    {
        if (!sessionValidKey($id)) {
            \trigger_error('Session ID is too long or contains illegal characters. Only the A-Z, a-z, 0-9, "-", and "," characters are allowed', \E_USER_WARNING);

            return false;
        }
        $path = sessionFilePath($this->basedir, $this->dirDepth, $id);
        if (null === $path) {
            \trigger_error('Failed to create session data file path. Too short session ID, invalid save_path or path length exceeds the maximum path length', \E_USER_WARNING);

            return false;
        }
        $this->fd = \fopen($path, 'c+b');
        if (false === $this->fd) {
            \trigger_error(\sprintf('open(%s, O_RDWR) failed', $path), \E_USER_WARNING);

            return false;
        }
        flock($this->fd, \LOCK_EX); // phasync\hooked\flock(): cooperative wait, see this class's docblock
        $data = \stream_get_contents($this->fd);
        $this->sizeAtOpen = \strlen($data);

        return $data;
    }

    public function write(string $id, string $data): bool
    {
        if (null === $this->fd) {
            return false;
        }
        \rewind($this->fd);
        if (\strlen($data) < $this->sizeAtOpen) {
            \ftruncate($this->fd, 0);
        }
        $written = \fwrite($this->fd, $data);

        return false !== $written && \strlen($data) === $written;
    }

    public function close(): bool
    {
        if (null !== $this->fd) {
            \flock($this->fd, \LOCK_UN);
            \fclose($this->fd);
            $this->fd = null;
        }

        return true;
    }

    public function destroy(string $id): bool
    {
        $path = sessionFilePath($this->basedir, $this->dirDepth, $id);
        if (null !== $path && \is_file($path)) {
            return \unlink($path);
        }

        return true;
    }

    /** Matches native exactly: `gc()` is a no-op (returns `-1`) once `dirdepth > 0` ("cleanup should be handled by an external entity"). */
    public function gc(int $maxLifetime): int|false
    {
        if ($this->dirDepth > 0) {
            return -1;
        }
        if (!\is_dir($this->basedir)) {
            return 0;
        }
        $removed = 0;
        $now = \time();
        foreach (\glob($this->basedir . \DIRECTORY_SEPARATOR . 'sess_*') ?: [] as $file) {
            $mtime = @\filemtime($file);
            if (false !== $mtime && ($now - $mtime) > $maxLifetime) {
                if (@\unlink($file)) {
                    ++$removed;
                }
            }
        }

        return $removed;
    }

    public function validateId(string $id): bool
    {
        $path = sessionFilePath($this->basedir, $this->dirDepth, $id);

        return null !== $path && \is_file($path);
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        $path = sessionFilePath($this->basedir, $this->dirDepth, $id);
        if (null === $path) {
            return false;
        }
        if (!@\touch($path)) {
            return $this->write($id, $data);
        }

        return true;
    }

    public function createId(): string
    {
        return \session_create_id();
    }
}

/**
 * Adapts a custom save handler -- a `\SessionHandlerInterface` object (optionally also
 * `\SessionIdInterface`/`\SessionUpdateTimestampHandlerInterface`), or the six-to-nine-callables
 * form `session_set_save_handler()` also accepts -- to {@see SessionBackend}, calling it exactly
 * the way native PHP does: no locking of this package's own added on top (the same as native --
 * only the files handler locks; a Redis/Memcached-backed one manages its own concurrency).
 *
 * @internal
 */
final class UserSessionBackend implements SessionBackend
{
    /**
     * @param \Closure(string,string):bool      $openFn
     * @param \Closure():bool                   $closeFn
     * @param \Closure(string):(string|false)   $readFn
     * @param \Closure(string,string):bool      $writeFn
     * @param \Closure(string):bool             $destroyFn
     * @param \Closure(int):(int|false)         $gcFn
     * @param null|\Closure():string            $createIdFn
     * @param null|\Closure(string):bool        $validateIdFn
     * @param null|\Closure(string,string):bool $updateTimestampFn
     */
    public function __construct(
        private readonly \Closure $openFn,
        private readonly \Closure $closeFn,
        private readonly \Closure $readFn,
        private readonly \Closure $writeFn,
        private readonly \Closure $destroyFn,
        private readonly \Closure $gcFn,
        private readonly ?\Closure $createIdFn = null,
        private readonly ?\Closure $validateIdFn = null,
        private readonly ?\Closure $updateTimestampFn = null,
    ) {
    }

    /**
     * `$handler instanceof SessionIdInterface`/`SessionUpdateTimestampHandlerInterface` is enough,
     * but native also accepts the matching method existing without the interface declared (BC,
     * confirmed in `session_set_save_handler()`'s own source) -- `method_exists()` covers both.
     */
    public static function fromHandler(object $handler): self
    {
        return new self(
            $handler->open(...),
            $handler->close(...),
            $handler->read(...),
            $handler->write(...),
            $handler->destroy(...),
            $handler->gc(...),
            \method_exists($handler, 'create_sid') ? $handler->create_sid(...) : null,
            \method_exists($handler, 'validateId') ? $handler->validateId(...) : null,
            \method_exists($handler, 'updateTimestamp') ? $handler->updateTimestamp(...) : null,
        );
    }

    public function open(string $savePath, string $name): bool
    {
        return ($this->openFn)($savePath, $name);
    }

    public function read(string $id): string|false
    {
        return ($this->readFn)($id);
    }

    public function write(string $id, string $data): bool
    {
        return ($this->writeFn)($id, $data);
    }

    public function close(): bool
    {
        return ($this->closeFn)();
    }

    public function destroy(string $id): bool
    {
        return ($this->destroyFn)($id);
    }

    public function gc(int $maxLifetime): int|false
    {
        return ($this->gcFn)($maxLifetime);
    }

    public function validateId(string $id): bool
    {
        return null === $this->validateIdFn || ($this->validateIdFn)($id);
    }

    public function updateTimestamp(string $id, string $data): bool
    {
        return null === $this->updateTimestampFn ? $this->write($id, $data) : ($this->updateTimestampFn)($id, $data);
    }

    public function createId(): string
    {
        return null === $this->createIdFn ? \session_create_id() : ($this->createIdFn)();
    }
}

/**
 * `save_path`'s `N;MODE;PATH` form (`ps_files_open_path()`, confirmed empirically): up to two
 * `;`-separated prefixes -- `N` (subdirectory depth, decimal) and `MODE` (new-file permissions,
 * octal) -- before the actual path; either or both may be omitted. `''` falls back to
 * `sys_get_temp_dir()`, same as native's own empty-save_path fallback.
 *
 * @return array{int, int, string} [dirDepth, fileMode, basedir]
 */
function parseSavePath(string $savePath): array
{
    if ('' === $savePath) {
        $savePath = \sys_get_temp_dir();
    }
    $parts = \explode(';', $savePath, 3);

    return match (\count($parts)) {
        1 => [0, 0o600, $parts[0]],
        2 => [(int) $parts[0], 0o600, $parts[1]],
        default => [(int) $parts[0], \intval($parts[1], 8), $parts[2]],
    };
}

/**
 * `basedir/<dirDepth chars of $id, one per subdirectory>/sess_<id>` -- confirmed empirically
 * against `ps_files_path_create()`; `null` when `$id` is too short for `$dirDepth` (same failure
 * native reports as "Failed to create session data file path").
 */
function sessionFilePath(string $basedir, int $dirDepth, string $id): ?string
{
    if (\strlen($id) <= $dirDepth) {
        return null;
    }
    $path = \rtrim($basedir, '/\\');
    for ($i = 0; $i < $dirDepth; ++$i) {
        $path .= \DIRECTORY_SEPARATOR . $id[$i];
    }

    return $path . \DIRECTORY_SEPARATOR . 'sess_' . $id;
}

/** `php_session_valid_key()`: `a-z`, `A-Z`, `0-9`, `-`, `,` only, non-empty, at most 256 chars. */
function sessionValidKey(string $id): bool
{
    return '' !== $id && \strlen($id) <= 256 && 1 === \preg_match('/^[a-zA-Z0-9,-]+$/', $id);
}

/**
 * Keeps `$_SESSION` -- a plain global, unlike `$_GET`/`$_POST`/`$_COOKIE`/`$_FILES` (those are
 * already per-`\Scope`, built into `\Scope` itself, confirmed in its own source) -- a request's
 * own: a `phasync::onScopeChange()` hook (the mechanism `swerve-modes`' README documents for
 * exactly this, "per-request process state, for framework authors") saves the leaving scope's
 * live `$_SESSION` into a `WeakMap` slot and loads the entering scope's. Installed once, lazily,
 * on the first `session_start()` call (an application that never touches sessions pays nothing);
 * stays registered "for the life of the event loop", which -- confirmed empirically against how
 * Swerve itself nests `phasync::run()` per request inside one long-lived connection coroutine --
 * is the life of the worker process, not of one request's `run()`.
 */
function ensureSessionScopeSwapInstalled(): void
{
    static $installed = false;
    if ($installed) {
        return;
    }
    $installed = true;
    $table = new \WeakMap();
    \phasync::onScopeChange(static function (\Scope $new, ?\Scope $old) use ($table): void {
        if (null !== $old) {
            $table[$old] = $_SESSION ?? [];
        }
        $_SESSION = $table[$new] ?? [];
    });
}

/**
 * This request's session options: `session_start()`'s own `$options` argument, over whatever
 * `$existing` already holds -- `session_save_path()`/`session_name()`/`session_cache_limiter()`/
 * `session_cache_expire()`/`session_module_name()`/`session_set_cookie_params()` called *before*
 * `session_start()` each set one key of {@see SessionState::$options} directly (matching native:
 * those calls change the same global `session_start()` later reads), so this only falls back to a
 * fresh `session.*` ini read for a key `$existing` has never touched.
 *
 * @param array<string, mixed> $existing
 * @param array<string, mixed> $given
 */
function resolveSessionOptions(array $existing, array $given): array
{
    $defaults = [
        'save_path' => (string) \ini_get('session.save_path'),
        'save_handler' => (string) \ini_get('session.save_handler'),
        'name' => (string) \ini_get('session.name'),
        'serialize_handler' => (string) \ini_get('session.serialize_handler'),
        'use_strict_mode' => (bool) \ini_get('session.use_strict_mode'),
        'use_cookies' => (bool) \ini_get('session.use_cookies'),
        'use_only_cookies' => (bool) \ini_get('session.use_only_cookies'),
        'cache_limiter' => (string) \ini_get('session.cache_limiter'),
        'cache_expire' => (int) \ini_get('session.cache_expire'),
        'gc_probability' => (int) \ini_get('session.gc_probability'),
        'gc_divisor' => \max(1, (int) \ini_get('session.gc_divisor')),
        'gc_maxlifetime' => (int) \ini_get('session.gc_maxlifetime'),
        'lazy_write' => (bool) \ini_get('session.lazy_write'),
        'read_and_close' => false,
        'cookie_lifetime' => (int) \ini_get('session.cookie_lifetime'),
        'cookie_path' => (string) \ini_get('session.cookie_path'),
        'cookie_domain' => (string) \ini_get('session.cookie_domain'),
        'cookie_secure' => (bool) \ini_get('session.cookie_secure'),
        'cookie_httponly' => (bool) \ini_get('session.cookie_httponly'),
        'cookie_samesite' => (string) \ini_get('session.cookie_samesite'),
        'cookie_partitioned' => (bool) \ini_get('session.cookie_partitioned'),
    ];
    foreach ($existing as $key => $value) {
        if (\array_key_exists($key, $defaults)) {
            $defaults[$key] = $value;
        }
    }
    foreach ($given as $key => $value) {
        if (!\array_key_exists($key, $defaults)) {
            \trigger_error(\sprintf('session_start(): Unknown key "%s" in options array', $key), \E_USER_WARNING);

            continue;
        }
        $defaults[$key] = \is_bool($defaults[$key]) ? (bool) $value : (\is_int($defaults[$key]) ? (int) $value : (string) $value);
    }

    return $defaults;
}

/** `session_get_cookie_params()`'s own shape (confirmed empirically, including key order), from a resolved options array. */
function sessionCookieParamsFromOptions(array $options): array
{
    return [
        'lifetime' => $options['cookie_lifetime'],
        'path' => $options['cookie_path'],
        'domain' => $options['cookie_domain'],
        'secure' => $options['cookie_secure'],
        'partitioned' => $options['cookie_partitioned'],
        'httponly' => $options['cookie_httponly'],
        'samesite' => $options['cookie_samesite'],
    ];
}

/**
 * The session cookie, through this package's own {@see \phasync\hooked\setcookie()} (never the
 * engine's own cookie-sending, which this package's sessions never activate -- see
 * `session_functions.php`'s docblock). Sent once per request, at `session_start()`, same as
 * native sends it on every `session_start()` call regardless of whether the id is new.
 */
function sendSessionCookie(RequestState $state, SessionState $session): void
{
    if (!$session->options['use_cookies'] || $session->cookieSent) {
        return;
    }
    $session->cookieSent = true;
    $params = $session->cookieParams;
    $expires = $params['lifetime'] > 0 ? \time() + $params['lifetime'] : 0;
    $cookieOptions = [
        'expires' => $expires,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'partitioned' => $params['partitioned'],
    ];
    if ('' !== $params['samesite']) {
        $cookieOptions['samesite'] = $params['samesite'];
    }
    setcookie($session->name, $session->id, $cookieOptions);
}

/**
 * `session.cache_limiter`'s response headers (`nocache`/`private`/`private_no_expire`/`public`),
 * byte-for-byte confirmed against `ext/session/session.c`'s own `CACHE_LIMITER_FUNC`s -- through
 * this package's own {@see \phasync\hooked\header()}. `''` (the ini can disable this entirely)
 * sends nothing, same as native. The `Last-Modified` header `public`/`private_no_expire` also
 * send natively (the *running script's* own mtime) is not reproduced: this package's `$sapi`
 * contract has no script path to stat (see the README's "Deviations" section).
 */
function sendCacheLimiterHeaders(string $limiter, int $cacheExpireMinutes): void
{
    $expires = 'Expires: Thu, 19 Nov 1981 08:52:00 GMT';
    switch ($limiter) {
        case '':
            return;
        case 'nocache':
            header($expires);
            header('Cache-Control: no-store, no-cache, must-revalidate');
            header('Pragma: no-cache');

            return;
        case 'private':
            header($expires);
            header('Cache-Control: private, max-age=' . ($cacheExpireMinutes * 60));

            return;
        case 'private_no_expire':
            header('Cache-Control: private, max-age=' . ($cacheExpireMinutes * 60));

            return;
        case 'public':
            $gmt = \gmdate('D, d M Y H:i:s', \time() + $cacheExpireMinutes * 60) . ' GMT';
            header('Expires: ' . $gmt);
            header('Cache-Control: public, max-age=' . ($cacheExpireMinutes * 60));

            return;
    }
}
