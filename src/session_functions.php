<?php

namespace phasync\hooked;

/**
 * Cooperative, per-request replacements for PHP's `session_*` functions, matching ext-swerve's
 * `sapi()` contract (`swerve.stub.php`/README): "A request's session is written and closed the
 * way RSHUTDOWN would when it returns or throws; two requests on the same session id serialise on
 * the files handler's lock cooperatively instead of blocking the worker."
 *
 * Outside a request: every one calls the native function, unchanged. Inside one
 * ({@see \phasync\hooked\sapi()}): they read and write {@see RequestState::$session} and
 * `$_SESSION` (made a request's own, like `$_GET` etc., by
 * {@see ensureSessionScopeSwapInstalled()}) -- never the engine's own session module, which is
 * process-global (one `PS(id)`/`PS(session_status)` for the whole worker, confirmed in
 * `ext/session/php_session.h`), not per-`\Scope`: two concurrent `sapi()` calls each genuinely
 * starting their own native session would corrupt each other's. `session_encode()`/
 * `session_decode()`'s own native implementations need an *active* native session to work at all
 * (confirmed empirically) and so are not used either; {@see sessionEncode()}/{@see sessionDecode()}
 * (`session_serialize.php`) reimplement all three `session.serialize_handler` formats in pure PHP
 * instead, confirmed byte-for-byte interoperable with native (round-tripped both ways against a
 * real `session_start()`/`session_write_close()`).
 *
 * The default `'files'` backend ({@see FilesSessionBackend}) is the one place that actually
 * waits: its `flock()` is {@see \phasync\hooked\flock()}, so a second request opening the same
 * session id waits as a coroutine while others run, exactly the contract's own wording. A custom
 * save handler ({@see UserSessionBackend}) is called exactly as PHP calls one -- open/read/write/
 * close/destroy/gc, `SessionIdInterface`'s `create_sid()`, `SessionUpdateTimestampHandlerInterface`'s
 * `validateId()`/`updateTimestamp()` -- with no extra locking imposed on top, same as native (only
 * the files handler locks itself; others manage their own concurrency).
 */

function session_start(array $options = []): bool
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_start($options);
    }
    $session = $state->session ??= new SessionState();
    if (\PHP_SESSION_ACTIVE === $session->status) {
        \trigger_error('session_start(): Ignoring session_start() because a session is already active', \E_USER_NOTICE);

        return false;
    }
    ensureSessionScopeSwapInstalled();
    $resolved = resolveSessionOptions($session->options, $options);
    $session->options = $resolved;
    $session->name = $resolved['name'];
    $session->cookieParams = sessionCookieParamsFromOptions($resolved);
    $session->backend ??= new FilesSessionBackend();

    $id = $session->id;
    if ('' === $id && $resolved['use_cookies'] && isset($_COOKIE[$session->name])) {
        $id = (string) $_COOKIE[$session->name];
    }
    $haveId = '' !== $id && sessionValidKey($id);
    if (!$haveId) {
        $id = $session->backend->createId();
    }

    $session->backend->open($resolved['save_path'], $session->name);

    // as ext/session: strict mode refuses an unknown id whether it came from the client or session_id()
    if ($haveId && $resolved['use_strict_mode'] && !$session->backend->validateId($id)) {
        $id = $session->backend->createId();
    }

    $raw = $session->backend->read($id);
    if (false === $raw) {
        $session->backend->close();

        return false;
    }
    $session->id = $id;
    $session->rawAtOpen = $raw;
    $session->status = \PHP_SESSION_ACTIVE;
    $_SESSION = sessionDecode($raw, $resolved['serialize_handler']) ?? [];

    sendSessionCookie($state, $session);
    sendCacheLimiterHeaders($resolved['cache_limiter'], $resolved['cache_expire']);
    runGcByProbability($session);

    if ($resolved['read_and_close']) {
        closeSession($session, write: false);
    }

    return true;
}

/** `session_status() === PHP_SESSION_ACTIVE`'s own gate every write/close/destroy function shares. */
function requireActiveSession(RequestState $state, string $function): ?SessionState
{
    $session = $state->session;
    if (null === $session || \PHP_SESSION_ACTIVE !== $session->status) {
        return null;
    }

    return $session;
}

function session_write_close(): bool
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_write_close();
    }
    $session = requireActiveSession($state, 'session_write_close');
    if (null === $session) {
        return false;
    }

    return closeSession($session, write: true);
}

/** `@alias session_write_close` */
function session_commit(): bool
{
    return session_write_close();
}

function session_abort(): bool
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_abort();
    }
    $session = requireActiveSession($state, 'session_abort');
    if (null === $session) {
        return false;
    }

    return closeSession($session, write: false);
}

/**
 * Writes (unless `$write` is false, `session_abort()`'s case) and closes: the shared tail of
 * `session_write_close()`/`session_abort()`/`session_start()`'s own `read_and_close` and the
 * request-end RSHUTDOWN equivalent ({@see \phasync\hooked\sapi()}'s teardown).
 * `session.lazy_write` (default on): skips the write, calling `updateTimestamp()` instead, when
 * the encoded data hasn't actually changed since open -- native's own optimisation, reproduced by
 * comparing the freshly re-encoded bytes to what was read, not a cheaper dirty flag (this package
 * has no hook on `$_SESSION` writes to maintain one precisely).
 */
function closeSession(SessionState $session, bool $write): bool
{
    $ok = true;
    if ($write) {
        $encoded = sessionEncode($_SESSION, $session->options['serialize_handler']) ?? '';
        if ($session->options['lazy_write'] && $encoded === $session->rawAtOpen) {
            $ok = $session->backend->updateTimestamp($session->id, $encoded);
        } else {
            $ok = $session->backend->write($session->id, $encoded);
        }
    }
    $session->backend->close();
    $session->status = \PHP_SESSION_NONE;

    return $ok;
}

function session_destroy(): bool
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_destroy();
    }
    $session = $state->session;
    if (null === $session || \PHP_SESSION_ACTIVE !== $session->status) {
        \trigger_error('session_destroy(): Trying to destroy uninitialized session', \E_USER_WARNING);

        return false;
    }
    $ok = $session->backend->destroy($session->id);
    $session->backend->close();
    $session->status = \PHP_SESSION_NONE;
    $session->id = '';
    $_SESSION = [];

    return $ok;
}

function session_unset(): bool
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_unset();
    }
    if (null === requireActiveSession($state, 'session_unset')) {
        return false;
    }
    $_SESSION = [];

    return true;
}

/** Re-reads the session's stored data fresh, discarding any in-memory `$_SESSION` changes. */
function session_reset(): bool
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_reset();
    }
    $session = requireActiveSession($state, 'session_reset');
    if (null === $session) {
        return false;
    }
    $raw = $session->backend->read($session->id);
    if (false === $raw) {
        return false;
    }
    $_SESSION = sessionDecode($raw, $session->options['serialize_handler']) ?? [];

    return true;
}

function session_id(?string $id = null): string|false
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_id($id);
    }
    $session = $state->session ??= new SessionState();
    if (null !== $id && \PHP_SESSION_ACTIVE === $session->status) {
        \trigger_error('session_id(): Session ID cannot be changed when a session is active', \E_USER_WARNING);

        return false;
    }
    $old = $session->id;
    if (null !== $id) {
        $session->id = $id;
    }

    return '' === $old ? false : $old;
}

function session_name(?string $name = null): string|false
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_name($name);
    }
    $session = $state->session ??= new SessionState();
    if (null !== $name && \PHP_SESSION_ACTIVE === $session->status) {
        \trigger_error('session_name(): Session name cannot be changed when a session is active', \E_USER_WARNING);

        return false;
    }
    $old = $session->name;
    if (null !== $name) {
        $session->name = $name;
    }

    return $old;
}

function session_status(): int
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_status();
    }

    return $state->session->status ?? \PHP_SESSION_NONE;
}

function session_regenerate_id(bool $delete_old_session = false): bool
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_regenerate_id($delete_old_session);
    }
    $session = requireActiveSession($state, 'session_regenerate_id');
    if (null === $session) {
        \trigger_error('session_regenerate_id(): Session ID cannot be regenerated when there is no active session', \E_USER_WARNING);

        return false;
    }
    if ($delete_old_session) {
        $session->backend->destroy($session->id);
    } else {
        $session->backend->write($session->id, sessionEncode($_SESSION, $session->options['serialize_handler']) ?? '');
    }
    $session->backend->close();

    $newId = $session->backend->createId();
    if ($session->options['use_strict_mode']) {
        for ($attempts = 3; $attempts > 0 && $session->backend->validateId($newId); --$attempts) {
            $newId = $session->backend->createId();
        }
    }
    $session->backend->open($session->options['save_path'], $session->name);
    $session->backend->read($newId); // opens/locks the new id's file; $_SESSION keeps its contents
    $session->id = $newId;
    $session->cookieSent = false;
    sendSessionCookie($state, $session);

    return true;
}

function session_create_id(string $prefix = ''): string|false
{
    // Never waits: random bytes plus formatting, same outside a request or in -- always native.
    return \session_create_id($prefix);
}

function session_encode(): string|false
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_encode();
    }
    $session = requireActiveSession($state, 'session_encode');
    if (null === $session) {
        \trigger_error('session_encode(): Cannot encode non-existent session', \E_USER_WARNING);

        return false;
    }

    return sessionEncode($_SESSION, $session->options['serialize_handler']) ?? false;
}

function session_decode(string $data): bool
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_decode($data);
    }
    $session = requireActiveSession($state, 'session_decode');
    if (null === $session) {
        \trigger_error('session_decode(): Session data cannot be decoded when there is no active session', \E_USER_WARNING);

        return false;
    }
    $decoded = sessionDecode($data, $session->options['serialize_handler']);
    $_SESSION = $decoded ?? [];

    return null !== $decoded;
}

/**
 * Before `session_start()`: the resolved `cookie_*` options (`session_set_cookie_params()` writes
 * those directly, in {@see SessionState::$options}, the same single source of truth
 * `resolveSessionOptions()` reads at `session_start()` -- matching native, where it changes the
 * same global `session_start()` later reads). After: the exact params actually used, frozen in
 * {@see SessionState::$cookieParams} at that point, same as native's getter/setter pair.
 */
function session_get_cookie_params(): array
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_get_cookie_params();
    }
    $session = $state->session;
    if (null !== $session && \PHP_SESSION_ACTIVE === $session->status) {
        return $session->cookieParams;
    }

    return sessionCookieParamsFromOptions(resolveSessionOptions($session?->options ?? [], []));
}

function session_set_cookie_params(array|int $lifetime_or_options, ?string $path = null, ?string $domain = null, ?bool $secure = null, ?bool $httponly = null): bool
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_set_cookie_params($lifetime_or_options, $path, $domain, $secure, $httponly);
    }
    $session = $state->session ??= new SessionState();
    $current = sessionCookieParamsFromOptions(resolveSessionOptions($session->options, []));
    if (\is_array($lifetime_or_options)) {
        foreach ($lifetime_or_options as $key => $value) {
            if (!\array_key_exists($key, $current)) {
                \trigger_error(\sprintf('session_set_cookie_params(): Argument #1 ($lifetime_or_options) option "%s" is invalid', $key), \E_USER_WARNING);

                return false;
            }
            $current[$key] = $value;
        }
    } else {
        $current['lifetime'] = $lifetime_or_options;
        if (null !== $path) {
            $current['path'] = $path;
        }
        if (null !== $domain) {
            $current['domain'] = $domain;
        }
        if (null !== $secure) {
            $current['secure'] = $secure;
        }
        if (null !== $httponly) {
            $current['httponly'] = $httponly;
        }
    }
    $session->options['cookie_lifetime'] = $current['lifetime'];
    $session->options['cookie_path'] = $current['path'];
    $session->options['cookie_domain'] = $current['domain'];
    $session->options['cookie_secure'] = $current['secure'];
    $session->options['cookie_httponly'] = $current['httponly'];
    $session->options['cookie_samesite'] = $current['samesite'];
    $session->options['cookie_partitioned'] = $current['partitioned'];

    return true;
}

function session_save_path(?string $path = null): string|false
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_save_path($path);
    }
    $session = $state->session ??= new SessionState();
    $old = $session->options['save_path'] ?? (string) \ini_get('session.save_path');
    if (null !== $path) {
        $session->options['save_path'] = $path;
    }

    return $old;
}

function session_module_name(?string $module = null): string|false
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_module_name($module);
    }
    $session = $state->session ??= new SessionState();
    $old = $session->options['save_handler'] ?? (string) \ini_get('session.save_handler');
    if (null !== $module) {
        $session->options['save_handler'] = $module;
    }

    return $old;
}

function session_cache_limiter(?string $value = null): string|false
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_cache_limiter($value);
    }
    $session = $state->session ??= new SessionState();
    $old = $session->options['cache_limiter'] ?? (string) \ini_get('session.cache_limiter');
    if (null !== $value) {
        $session->options['cache_limiter'] = $value;
    }

    return $old;
}

function session_cache_expire(?int $value = null): int|false
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_cache_expire($value);
    }
    $session = $state->session ??= new SessionState();
    $old = $session->options['cache_expire'] ?? (int) \ini_get('session.cache_expire');
    if (null !== $value) {
        $session->options['cache_expire'] = $value;
    }

    return $old;
}

/**
 * `session_set_save_handler()`'s two forms: an object (`\SessionHandlerInterface`, `$close` is
 * really `$register_shutdown`, default true) or six-to-nine callables. Called as PHP calls one --
 * see this file's own docblock.
 */
function session_set_save_handler(
    $open,
    $close = true,
    ?callable $read = null,
    ?callable $write = null,
    ?callable $destroy = null,
    ?callable $gc = null,
    ?callable $create_sid = null,
    ?callable $validate_sid = null,
    ?callable $update_timestamp = null,
): bool {
    $state = currentRequestState();
    if (null === $state) {
        return \session_set_save_handler($open, $close, $read, $write, $destroy, $gc, $create_sid, $validate_sid, $update_timestamp);
    }
    $session = $state->session ??= new SessionState();
    if (\PHP_SESSION_ACTIVE === $session->status) {
        \trigger_error('session_set_save_handler(): Session save handler cannot be changed when a session is active', \E_USER_WARNING);

        return false;
    }
    if (\is_object($open) && null === $read) {
        $session->backend = UserSessionBackend::fromHandler($open);
        $session->registerShutdown = \is_bool($close) ? $close : true;
    } else {
        if (null === $read || null === $write || null === $destroy || null === $gc) {
            \trigger_error('session_set_save_handler(): open, close, read, write, destroy and gc callables are all required', \E_USER_WARNING);

            return false;
        }
        $session->backend = new UserSessionBackend(
            \Closure::fromCallable($open),
            \Closure::fromCallable($close),
            \Closure::fromCallable($read),
            \Closure::fromCallable($write),
            \Closure::fromCallable($destroy),
            \Closure::fromCallable($gc),
            null === $create_sid ? null : \Closure::fromCallable($create_sid),
            null === $validate_sid ? null : \Closure::fromCallable($validate_sid),
            null === $update_timestamp ? null : \Closure::fromCallable($update_timestamp),
        );
        $session->registerShutdown = true;
    }
    $session->options['save_handler'] = 'user';

    return true;
}

function session_gc(): int|false
{
    $state = currentRequestState();
    if (null === $state) {
        return \session_gc();
    }
    $session = requireActiveSession($state, 'session_gc');
    if (null === $session) {
        \trigger_error('session_gc(): Session is not active', \E_USER_WARNING);

        return false;
    }

    return $session->backend->gc($session->options['gc_maxlifetime']);
}

/** `session.gc_probability`/`gc_divisor`: matches native's own `random_range(0, divisor-1) < probability` check. */
function runGcByProbability(SessionState $session): void
{
    if ($session->options['gc_probability'] > 0 && \random_int(0, $session->options['gc_divisor'] - 1) < $session->options['gc_probability']) {
        $session->backend->gc($session->options['gc_maxlifetime']);
    }
}

/**
 * This package's own `sapi()` already write-closes every active session at request end
 * unconditionally (`session_set_save_handler()`'s `$register_shutdown: false` skips only that --
 * see `sapi.php`'s own teardown): native's shutdown-function registration has nothing to add
 * inside a request, so this is a no-op there, matching the one real effect that matters.
 */
/**
 * `sapi()`'s own RSHUTDOWN equivalent, called once the request's `$code` has returned or thrown:
 * writes and closes an active session, same as a real RSHUTDOWN would -- unless
 * `session_set_save_handler()`'s `$register_shutdown` was explicitly `false`, matching native's
 * own meaning for that flag.
 */
function closeSessionAtRequestEnd(RequestState $state): void
{
    $session = $state->session;
    if (null !== $session && \PHP_SESSION_ACTIVE === $session->status && $session->registerShutdown) {
        closeSession($session, write: true);
    }
}

function session_register_shutdown(): void
{
    $state = currentRequestState();
    if (null === $state) {
        \session_register_shutdown();

        return;
    }
    if (null !== $state->session) {
        $state->session->registerShutdown = true;
    }
}
