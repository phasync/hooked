<?php

namespace phasync\hooked;

/**
 * Internal plumbing for {@see \phasync\hooked\sapi()} and everything that behaves differently
 * inside one: output buffering, headers, the request body and uploaded files.
 *
 * Not part of the public API: phasync-babel never rewrites calls to anything here, and none of it
 * is listed in map.php.
 *
 * @internal
 */

/**
 * One level of a request's own, emulated output-buffering stack ({@see RequestState::$obStack}).
 * Never a real PHP output handler: the request's `ob_start()` and friends only ever touch this
 * array, never the process's real one (that one holds exactly one real handler for the whole
 * process's life, see {@see ensureOutputRouterInstalled()}).
 *
 * @internal
 */
final class ObLevel
{
    /** Has {@see invokeLevel()} called `$callback` at least once (the PHP_OUTPUT_HANDLER_START bit). */
    public bool $started = false;

    /** Raw, unprocessed bytes written since the last time this level's callback ran. */
    public string $buffer = '';

    /**
     * @param \Closure(string,int):mixed $callback   `$rawCallback ?? fn ($buf, $phase) => $buf`:
     *                                                 a plain buffer (no callback given to
     *                                                 `ob_start()`) behaves exactly like one whose
     *                                                 callback returns its argument unchanged.
     * @param bool                        $hasCallback whether `ob_start()` was actually given one
     *                                                 (`ob_get_status()`'s `type` field: 1 or 0)
     * @param int                         $flags       the *ability* flags only (CLEANABLE(0x10) |
     *                                                 FLUSHABLE(0x20) | REMOVABLE(0x40) subset
     *                                                 requested of `ob_start()`'s `$flags`)
     */
    public function __construct(
        public readonly \Closure $callback,
        public readonly bool $hasCallback,
        public readonly int $chunkSize,
        public readonly int $flags,
        public readonly string $name,
    ) {
    }
}

/**
 * Everything that is one request's own for the duration of one {@see \phasync\hooked\sapi()} call:
 * keyed by `\Scope::getCurrent()` at the moment `sapi()` was called, in {@see requestStateTable()},
 * the same mechanism {@see \phasync\hooked\set_sapi_name()} already uses for the SAPI name. Every
 * fiber started inside `$code` while that `\Scope` is current (`phasync::run()`/`phasync::go()`
 * nest inside it, per {@see \Scope::run()}) sees the same instance.
 *
 * @internal
 */
final class RequestState
{
    /** `http_response_code()`'s own tracked value; `0` means "never set" (reports `false`). */
    public int $status = 0;

    /** The *whole* original line of a `header('HTTP/1.1 ...')` call, verbatim; `null`: none yet. */
    public ?string $statusLine = null;

    /** @var list<string> raw "Name: value" lines, in the order `headers_list()` reports them */
    public array $headerLines = [];

    public bool $headersSent = false;

    /** True while {@see sendHeadersIfNeeded()} is running: guards against its own reentrancy. */
    public bool $headersSending = false;

    public string $headersSentFile = '';
    public int $headersSentLine = 0;

    /** `header_register_callback()`'s one-shot callback; cleared once it runs. */
    public ?\Closure $headerCallback = null;

    public bool $connectionAborted = false;

    /** @var list<ObLevel> this request's own output-buffering stack; empty: output leaves at once */
    public array $obStack = [];

    /** `ob_implicit_flush()`'s setting for this request. */
    public bool $implicitFlush = false;

    /** Bytes that left the ob stack and are waiting for the writer coroutine to send them. */
    public string $pending = '';

    /** `$code` has returned or thrown: the writer drains {@see self::$pending} and stops. */
    public bool $ended = false;

    /** The coroutine writing {@see self::$pending} to `$sapi->output()`; started on first need. */
    public ?\Fiber $writer = null;

    /** Woken with `phasync::raiseFlag()` whenever {@see self::$pending} gains bytes or ends. */
    public object $wake;

    /** `$sapi->output()`, called once, the first time this request ever needs to write. */
    public mixed $outputStream = null;

    /** Has {@see ensureInputLoaded()} already consumed `$sapi->input()` (even if it was null). */
    public bool $inputLoaded = false;

    /** The request body, read fully, once; `''` when there was none. */
    public string $inputBody = '';

    /** `$sapi->request_info()`, called once, cached. */
    public ?array $requestInfo = null;

    /** `[file, line]` of the echo/print statement that produced this request's first output. */
    public ?array $outputLocation = null;

    /** @var list<string> temp files {@see \phasync\hooked\request_parse_body()} wrote, removed when the request ends */
    public array $tempFiles = [];

    /** @var array<string, true> tmp_name => true: what {@see \phasync\hooked\is_uploaded_file()} accepts */
    public array $uploadedFiles = [];

    /** `null` until `session_start()` -- see `session_internal.php`'s own docblocks. */
    public ?SessionState $session = null;

    public function __construct(public readonly object $sapi)
    {
        $this->wake = new \stdClass();
    }
}

/**
 * @return \WeakMap<\Scope, RequestState>
 */
function requestStateTable(): \WeakMap
{
    static $table = null;

    return $table ??= new \WeakMap();
}

/** The current request's state, or `null` outside of one. */
function currentRequestState(): ?RequestState
{
    return requestStateTable()[\Scope::getCurrent()] ?? null;
}

/**
 * Installs the one real output handler this package ever uses, at the bottom of PHP's real
 * output-buffering stack, the first time any request ever needs it (lazily, outside of any
 * request -- the very first `sapi()` call in the process). `ob_start(outputRouter(...), 1)`:
 * chunk size 1 makes PHP invoke it after every single write, so every echo, `print`, inline HTML,
 * `printf`, `var_dump()`, displayed error and C extension's output reaches it, with no rewriting
 * of any of that needed.
 *
 * Installed once, forever -- but hidden: every `phasync\hooked` `ob_*` replacement that reports
 * levels, status or handler names, or that ends/cleans/flushes the current one, is adjusted
 * ({@see routerInstalled()}, used throughout `ob_functions.php`) to read as if this one real
 * level, always the bottom-most (nothing is installed before it, ever), simply did not exist -- a
 * level the application opens itself outside a request still works, natively, right above it.
 */
function ensureOutputRouterInstalled(): void
{
    if (routerInstalled()) {
        return;
    }
    routerInstalled(true);
    \ob_start(outputRouter(...), 1);
}

/**
 * Whether {@see ensureOutputRouterInstalled()} has installed the router in this process yet.
 * `$set`, when given, records it (called once, by `ensureOutputRouterInstalled()` itself, right
 * before installing it).
 */
function routerInstalled(?bool $set = null): bool
{
    static $installed = false;
    if (null !== $set) {
        $installed = $set;
    }

    return $installed;
}

/**
 * The real native output stack's levels, outside a request, with the router's own entry (always
 * index `0`, the bottom -- nothing is ever installed before it) removed and every remaining
 * `'level'` decremented by one, so a level the application opened itself reads exactly as it
 * would if the router did not exist. `[]` with nothing left, same as native `ob_get_status(true)`
 * reports with no levels at all.
 */
function nativeStatusWithoutRouter(): array
{
    $statuses = \ob_get_status(true);
    if (routerInstalled() && [] !== $statuses) {
        \array_shift($statuses);
        foreach ($statuses as &$status) {
            --$status['level'];
        }
    }

    return $statuses;
}

/** `ob_get_level()`'s real native count, outside a request, with the router's own level hidden. */
function nativeLevelCountOutsideRequest(): int
{
    return \count(nativeStatusWithoutRouter());
}

/**
 * The one real output handler. Must never suspend, and never call an `ob_*` function itself (it
 * would recurse into the very stack it is the bottom of): outside a request it is a pure
 * passthrough (`$buffer` reaches the real stdout, unaffected); inside one, every byte is handed to
 * {@see requestWrite()}, which starts at the top of *that request's own* (emulated) stack, and this
 * returns `''` either way -- PHP is told the real bottom handler consumed everything.
 */
function outputRouter(string $buffer, int $phase): string
{
    $state = currentRequestState();
    if (null === $state) {
        return $buffer;
    }
    if (!$state->headersSent && null === $state->outputLocation) {
        // Frame 0, read from here, names whatever PHP statement produced this output -- confirmed
        // empirically (a real ob_start() handler invoked by an echo sees the same thing), the
        // closest userland equivalent of php_output_get_start_filename()/_lineno(). Only captured
        // here, at the one real handler every write passes through: output that first leaves the
        // request through an explicit ob_flush()/ob_end_flush()/ob_get_flush() call, or through
        // the implicit flush of a still-open level at the end of sapi(), does not pass through
        // here first and is not attributed a location -- see the README's "Deviations" section.
        $frame = \debug_backtrace(\DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0] ?? null;
        $state->outputLocation = [$frame['file'] ?? '', $frame['line'] ?? 0];
    }
    requestWrite($state, $buffer);

    return '';
}

/**
 * Writes `$bytes` into the request's own output pipeline: the top of its `ob_start()` stack, or,
 * with an empty stack, straight to {@see deliverToClient()}. A level whose `chunk_size` is reached
 * is flushed (`PHP_OUTPUT_HANDLER_WRITE`) immediately, the same as a real handler's chunk size
 * would, cascading down exactly as nested real `ob_start()` handlers do (confirmed empirically
 * against native PHP: flushing an inner handler feeds its output into the one below without that
 * one itself flushing).
 */
function requestWrite(RequestState $state, string $bytes): void
{
    if ('' === $bytes) {
        return;
    }
    if ([] === $state->obStack) {
        deliverToClient($state, $bytes);

        return;
    }
    $top = $state->obStack[\array_key_last($state->obStack)];
    $top->buffer .= $bytes;
    if ($top->chunkSize > 0 && \strlen($top->buffer) >= $top->chunkSize) {
        invokeTopLevel($state, \PHP_OUTPUT_HANDLER_WRITE);
    }
}

/**
 * Runs the top level's callback for `$op` (one of `PHP_OUTPUT_HANDLER_WRITE`, `_FLUSH`, `_CLEAN`,
 * `_FINAL`, or `_FINAL | _CLEAN`), OR-ing in `PHP_OUTPUT_HANDLER_START` the first time this level's
 * callback ever runs (confirmed empirically to be how native handlers are invoked). The level is
 * popped off the stack for the duration of the call (reentrancy: output written by the callback
 * itself -- confirmed empirically to be real native behaviour -- goes to the level below, or to the
 * client, never back into this one) and pushed back afterwards unless `$pop` says to drop it for
 * good (the `_FINAL` ops).
 *
 * `$op & PHP_OUTPUT_HANDLER_CLEAN` discards the callback's return value (confirmed empirically:
 * the buffered content still reaches the callback, for its own side effects, but nothing is
 * forwarded); otherwise the returned string (the raw buffer, if the callback didn't return a
 * string) is passed to {@see requestWrite()} for the level now exposed below.
 */
function invokeTopLevel(RequestState $state, int $op, bool $pop = false): void
{
    $level = \array_pop($state->obStack);
    $phase = $op | ($level->started ? 0 : \PHP_OUTPUT_HANDLER_START);
    $level->started = true;
    $content = $level->buffer;
    $level->buffer = '';
    $result = ($level->callback)($content, $phase);
    if (!($op & \PHP_OUTPUT_HANDLER_CLEAN)) {
        $out = \is_string($result) ? $result : $content;
        // $level is not on the stack right now: this correctly targets the level below it (or the
        // client, with an empty stack) -- restoring $level *before* this, as a pushed-back-first
        // version once did, would make it target itself again (confirmed empirically: an infinite
        // loop re-triggering its own chunk_size on every call).
        requestWrite($state, $out);
    }
    if (!$pop) {
        $state->obStack[] = $level;
    }
}

/**
 * Bytes that have left the request's whole `ob_start()` stack (or found it empty): sent to the
 * client. Sends the response head first, if nothing has ({@see sendHeadersIfNeeded()}), then hands
 * the bytes to the writer coroutine ({@see ensureWriter()}) and wakes it.
 */
function deliverToClient(RequestState $state, string $bytes): void
{
    sendHeadersIfNeeded($state, true);
    if ($state->connectionAborted) {
        return; // the client is gone: later output is discarded, per the contract
    }
    $state->pending .= $bytes;
    ensureWriter($state);
    \phasync::raiseFlag($state->wake);
    if ($state->implicitFlush) {
        pokeSapiFlush($state);
    }
}

/**
 * Calls `$sapi->send_headers()` once, the first time it is needed: before the first byte ever
 * reaches {@see deliverToClient()} (`$fromOutput: true`, which also records the best-effort
 * `headers_sent()` location from the actual output statement, the same information
 * `php_output_get_start_filename()`/`_lineno()` hold natively -- confirmed empirically that
 * `debug_backtrace()`'s frame 0, read from inside a real output handler invoked by an echo
 * statement, names that very statement), or at the end of `sapi()` when `$code` produced no output
 * at all (`$fromOutput: false`, no location to report, matching what `headers_sent()` would say
 * natively in that case: `$code` itself can never observe `headers_sent() === true` from *that*
 * particular send, since it only happens after `$code` has already returned).
 *
 * Order confirmed empirically against native `sapi_send_headers()` (`php -S`): the default
 * `Content-Type` is added first, *then* `header_register_callback()`'s one-shot callback runs
 * (with `header()` inside it fully able to add more -- `headers_sent()` only becomes true
 * *after* the callback returns, so it is not itself blocked the way a later call from `$code`
 * is), and only then is the request actually marked as sent.
 */
function sendHeadersIfNeeded(RequestState $state, bool $fromOutput): void
{
    if ($state->headersSent || $state->headersSending) {
        return;
    }
    $state->headersSending = true;
    if ($fromOutput && null !== $state->outputLocation) {
        [$state->headersSentFile, $state->headersSentLine] = $state->outputLocation;
    }
    if (null === findHeader($state->headerLines, 'Content-Type')) {
        $default = defaultContentTypeHeader();
        if (null !== $default) {
            $state->headerLines[] = $default;
        }
    }
    if (null !== $state->headerCallback) {
        $callback = $state->headerCallback;
        $state->headerCallback = null;
        $callback();
    }
    $state->headersSent = true;
    $status = 0 !== $state->status ? $state->status : 200;
    $state->sapi->send_headers($status, $state->statusLine, $state->headerLines);
}

/** `Content-type: {default_mimetype}[; charset={default_charset}]`, or `null` if disabled by ini. */
function defaultContentTypeHeader(): ?string
{
    $mimetype = (string) \ini_get('default_mimetype');
    if ('' === $mimetype) {
        return null;
    }
    $charset = (string) \ini_get('default_charset');

    return 'Content-type: ' . $mimetype . ('' !== $charset ? '; charset=' . $charset : '');
}

/** The first "Name: value" line in `$headers` whose name matches `$name` case-insensitively, or `null`. */
function findHeader(array $headers, string $name): ?string
{
    foreach ($headers as $line) {
        $colon = \strpos($line, ':');
        if (false !== $colon && 0 === \strcasecmp(\substr($line, 0, $colon), $name)) {
            return $line;
        }
    }

    return null;
}

/** Starts the writer coroutine the first time a request has anything to send. */
function ensureWriter(RequestState $state): void
{
    if (null !== $state->writer) {
        return;
    }
    $state->writer = \phasync::go(static function () use ($state): void {
        while (true) {
            if ('' !== $state->pending) {
                $chunk = $state->pending;
                $state->pending = '';
                $written = hookedWriteLoop(requestOutputStream($state), $chunk);
                if (false === $written || \strlen($chunk) !== $written) {
                    // The client is gone (a real failure, or our own timeout returning false):
                    // later output is discarded, per the contract.
                    $state->connectionAborted = true;
                    $state->pending = '';

                    return;
                }

                continue;
            }
            if ($state->ended) {
                return;
            }
            \phasync::awaitFlag($state->wake);
        }
    });
}

/** `$sapi->output()`, called exactly once per request, the first time it is actually needed. */
function requestOutputStream(RequestState $state): mixed
{
    return $state->outputStream ??= $state->sapi->output();
}

/** `flush()`'s "push pending output" step, and `ob_implicit_flush()`'s per-write equivalent. */
function pokeSapiFlush(RequestState $state): void
{
    \phasync::raiseFlag($state->wake);
    if (\method_exists($state->sapi, 'flush')) {
        $state->sapi->flush();
    }
}

/**
 * Finalizes every level still on the request's stack, top to bottom, exactly as PHP's own shutdown
 * does for the real stack (confirmed empirically: an unclosed `ob_start()` is flushed, not
 * discarded, when the script ends) -- `PHP_OUTPUT_HANDLER_FINAL`, `PHP_OUTPUT_HANDLER_START` added
 * for a level that never ran. Called once, when `$code` returns or throws.
 */
function flushAllLevels(RequestState $state): void
{
    while ([] !== $state->obStack) {
        invokeTopLevel($state, \PHP_OUTPUT_HANDLER_FINAL, pop: true);
    }
}

/**
 * Waits for the writer coroutine to drain {@see RequestState::$pending} and stop, started only if
 * anything was ever written (a request that produced no output at all has no writer to await).
 * Called once, after {@see flushAllLevels()}, before `sapi()` returns -- "everything is written
 * before `sapi()` returns", per the contract.
 */
function drainWriter(RequestState $state): void
{
    $state->ended = true;
    if (null === $state->writer) {
        sendHeadersIfNeeded($state, false); // nothing was ever written: still send a response head
    } else {
        \phasync::raiseFlag($state->wake);
        \phasync::await($state->writer);
    }
}

/**
 * `$sapi->input()`, read fully into {@see RequestState::$inputBody}, exactly once, the first time
 * `php://input` or `request_parse_body()` is actually touched -- never for a request that touches
 * neither. Read cooperatively with {@see hookedReadLoop()} (the same loop
 * `stream_get_contents()`/`fpassthru()` are built on), to the stream's end: without `input()`, or
 * with it returning `null`, the body is `''`, same as the contract says.
 */
function ensureInputLoaded(RequestState $state): string
{
    if ($state->inputLoaded) {
        return $state->inputBody;
    }
    $state->inputLoaded = true;
    $stream = \method_exists($state->sapi, 'input') ? $state->sapi->input() : null;
    if (null === $stream) {
        return $state->inputBody;
    }
    $body = '';
    hookedReadLoop($stream, null, static function (string $chunk) use (&$body): void {
        $body .= $chunk;
    });
    $state->inputBody = $body;

    return $body;
}

/** `$sapi->request_info()`, called once, cached; `[]` when the method is absent. */
function requestInfo(RequestState $state): array
{
    return $state->requestInfo ??= (\method_exists($state->sapi, 'request_info') ? $state->sapi->request_info() : []);
}

/** `'php://input'`, matched the way the contract says: case-insensitively, the whole string. */
function isPhpInputPath(string $path): bool
{
    return 0 === \strcasecmp($path, 'php://input');
}

/**
 * A fresh, independent, seekable handle onto the request body: `php://input` can be opened and
 * read more than once natively (confirmed: PHP's own SAPIs buffer the raw POST body so a second
 * `fopen('php://input')` reads it again from the start) -- each call here gets its own
 * `php://temp` filled from {@see ensureInputLoaded()}'s single cached copy, rather than reading
 * `$sapi->input()` again.
 *
 * @return resource
 */
function openInputStream(RequestState $state): mixed
{
    $body = ensureInputLoaded($state);
    $stream = \fopen('php://temp', 'r+b');
    if ('' !== $body) {
        \fwrite($stream, $body);
        \rewind($stream);
    }

    return $stream;
}

/**
 * The display name {@see \phasync\hooked\ob_get_status()} reports for a callback, matching
 * `is_callable()`'s own name resolution for a string, a `[object, method]`/`[Class, method]`
 * array, and a plain function name, and a best-effort `{closure:file:line}` for a `\Closure`
 * (confirmed empirically against native PHP, which derives the name from the engine's own
 * `zend_get_callable_name()` -- not reachable from userland, so this is the closest userland
 * approximation; see the README's "Deviations" section).
 */
function callableName(callable $callback): string
{
    if (\is_string($callback)) {
        return $callback;
    }
    if ($callback instanceof \Closure) {
        $r = new \ReflectionFunction($callback);

        return '{closure:' . $r->getFileName() . ':' . $r->getStartLine() . '}';
    }
    if (\is_array($callback)) {
        [$objectOrClass, $method] = $callback;

        return (\is_object($objectOrClass) ? \get_class($objectOrClass) : $objectOrClass) . '::' . $method;
    }
    if (\is_object($callback)) {
        return \get_class($callback) . '::__invoke';
    }

    return (string) $callback;
}
