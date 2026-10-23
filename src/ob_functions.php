<?php

namespace phasync\hooked;

/**
 * Cooperative replacements for PHP's output-buffering functions and {@see \flush()}.
 *
 * Outside a request (no {@see currentRequestState()}): every one of these calls the native
 * function with the same arguments and returns its result, unchanged -- nothing here is specific
 * to coroutines; it is specific to being inside {@see \phasync\hooked\sapi()} -- *except* that
 * `ensureOutputRouterInstalled()`'s one real, permanent router (see its own docblock) is hidden
 * throughout: `ob_get_level()`, `ob_get_status()` and `ob_list_handlers()` read as if it did not
 * exist (via {@see nativeStatusWithoutRouter()}/{@see nativeLevelCountOutsideRequest()}), and the
 * end/get/flush/clean family treats "only the router is left" exactly like "no buffer at all"
 * (native's own messages for that case, not the gated-level ones) -- it is never itself flushed,
 * cleaned, or popped by code that does not know it is there. A level the application opens itself
 * outside a request, with a plain native `ob_start()`, still works exactly as it would without
 * this package, right above the hidden router.
 *
 * Inside one: they operate on {@see RequestState::$obStack}, the request's own emulated stack,
 * never the process's real one (which this package never touches again once
 * {@see ensureOutputRouterInstalled()} has installed its one real handler) -- matching native
 * PHP's own semantics for a handler's ability flags (`PHP_OUTPUT_HANDLER_CLEANABLE`/`_FLUSHABLE`/
 * `_REMOVABLE`), chunk-size triggering, and phase flags on the callback, confirmed empirically
 * against real `ob_start()` (see this package's README for the comparisons). `ob_get_level()`
 * reports only this request's own levels, same as the extension's `sapi()` and unlike plain PHP
 * running under ext-phasync's sibling without it.
 *
 * `trigger_error(..., E_USER_NOTICE)` is used for the gating notices native `ob_flush()`/
 * `ob_clean()`/`ob_end_flush()`/`ob_end_clean()`/`ob_get_flush()`/`ob_get_clean()` raise as plain
 * `E_NOTICE` (not raisable from userland PHP at all; see this package's README for this and
 * `ob_get_clean()`/`ob_get_flush()`'s own confirmed-quirky double native notice, not reproduced).
 */

const PHP_OUTPUT_HANDLER_ABILITY_MASK = \PHP_OUTPUT_HANDLER_CLEANABLE | \PHP_OUTPUT_HANDLER_FLUSHABLE | \PHP_OUTPUT_HANDLER_REMOVABLE;

function ob_start($callback = null, int $chunk_size = 0, int $flags = \PHP_OUTPUT_HANDLER_STDFLAGS): bool
{
    $state = currentRequestState();
    if (null === $state) {
        return \ob_start($callback, $chunk_size, $flags);
    }
    $hasCallback = null !== $callback;
    $level = new ObLevel(
        $hasCallback ? \Closure::fromCallable($callback) : static fn (string $buf, int $phase): string => $buf,
        $hasCallback,
        \max(0, $chunk_size),
        $flags & PHP_OUTPUT_HANDLER_ABILITY_MASK,
        $hasCallback ? callableName($callback) : 'default output handler',
    );
    $state->obStack[] = $level;

    return true;
}

function ob_get_contents(): string|false
{
    $state = currentRequestState();
    if (null === $state) {
        return \ob_get_contents();
    }
    if ([] === $state->obStack) {
        return false;
    }

    return $state->obStack[\array_key_last($state->obStack)]->buffer;
}

function ob_get_length(): int|false
{
    $state = currentRequestState();
    if (null === $state) {
        return \ob_get_length();
    }
    if ([] === $state->obStack) {
        return false;
    }

    return \strlen($state->obStack[\array_key_last($state->obStack)]->buffer);
}

function ob_get_level(): int
{
    $state = currentRequestState();
    if (null === $state) {
        return nativeLevelCountOutsideRequest();
    }

    return \count($state->obStack);
}

function ob_flush(): bool
{
    return endLevelOp('ob_flush', \PHP_OUTPUT_HANDLER_FLUSH, \PHP_OUTPUT_HANDLER_FLUSHABLE, 'flush', 'flush', pop: false, get: false);
}

function ob_clean(): bool
{
    return endLevelOp('ob_clean', \PHP_OUTPUT_HANDLER_CLEAN, \PHP_OUTPUT_HANDLER_CLEANABLE, 'delete', 'delete', pop: false, get: false);
}

function ob_end_flush(): bool
{
    return endLevelOp('ob_end_flush', \PHP_OUTPUT_HANDLER_FINAL, \PHP_OUTPUT_HANDLER_REMOVABLE, 'send', 'delete and flush', pop: true, get: false);
}

function ob_end_clean(): bool
{
    return endLevelOp('ob_end_clean', \PHP_OUTPUT_HANDLER_FINAL | \PHP_OUTPUT_HANDLER_CLEAN, \PHP_OUTPUT_HANDLER_REMOVABLE, 'discard', 'delete', pop: true, get: false);
}

function ob_get_flush(): string|false
{
    return endLevelOp('ob_get_flush', \PHP_OUTPUT_HANDLER_FINAL, \PHP_OUTPUT_HANDLER_REMOVABLE, 'send', 'delete and flush', pop: true, get: true);
}

function ob_get_clean(): string|false
{
    return endLevelOp('ob_get_clean', \PHP_OUTPUT_HANDLER_FINAL | \PHP_OUTPUT_HANDLER_CLEAN, \PHP_OUTPUT_HANDLER_REMOVABLE, 'discard', 'delete', pop: true, get: true, silentWhenEmpty: true);
}

/**
 * The common shape of every operation that acts on the top of the request's `ob_start()` stack:
 * `ob_flush()`/`ob_clean()` (`$pop: false`), `ob_end_flush()`/`ob_end_clean()` (`$pop: true`), and
 * `ob_get_flush()`/`ob_get_clean()` (`$pop: true, $get: true`, returning the raw buffered content
 * -- confirmed empirically to be the *unprocessed* text, never what the callback returns).
 *
 * Gated on `$requiredFlag` being set on the top level, confirmed empirically to be `_FLUSHABLE` for
 * `ob_flush()`, `_CLEANABLE` for `ob_clean()`, and `_REMOVABLE` -- not `_FLUSHABLE`/`_CLEANABLE` --
 * for all four `_end_`/`_get_` functions (popping is what needs permission; what happens to the
 * content once popped does not). A missing flag, or an empty stack, raises the notice (wording
 * confirmed empirically to differ between an empty stack, `$emptyVerb`, and a present-but-gated
 * level, `$gatedVerb`) and changes nothing -- the level, if any, is left exactly as it was, still
 * holding whatever was buffered. `ob_get_clean()` on an empty stack is a confirmed, real native
 * quirk: no notice at all, just `false` (every other function here does warn) -- not reproduced
 * for any function but this one specifically, matching what was observed.
 */
function endLevelOp(string $function, int $op, int $requiredFlag, string $gatedVerb, string $emptyVerb, bool $pop, bool $get, bool $silentWhenEmpty = false): string|bool
{
    $state = currentRequestState();
    if (null === $state) {
        // With nothing but the hidden router left, this must act exactly like "no buffer at
        // all" (native's own wording for that -- not the gated-level one -- and, for
        // ob_get_clean(), its confirmed silent quirk): the router is REMOVABLE/FLUSHABLE/
        // CLEANABLE (ob_start()'s own default flags), so calling the *native* function here
        // unconditionally would actually flush, clean or pop it.
        if (nativeLevelCountOutsideRequest() <= 0) {
            if (!$silentWhenEmpty) {
                \trigger_error(\sprintf('%s(): Failed to %s buffer. No buffer to %s', $function, $emptyVerb, $emptyVerb), \E_USER_NOTICE);
            }

            return false;
        }

        return match ($function) {
            'ob_flush' => \ob_flush(),
            'ob_clean' => \ob_clean(),
            'ob_end_flush' => \ob_end_flush(),
            'ob_end_clean' => \ob_end_clean(),
            'ob_get_flush' => \ob_get_flush(),
            'ob_get_clean' => \ob_get_clean(),
        };
    }
    if ([] === $state->obStack) {
        if (!$silentWhenEmpty) {
            \trigger_error(\sprintf('%s(): Failed to %s buffer. No buffer to %s', $function, $emptyVerb, $emptyVerb), \E_USER_NOTICE);
        }

        return $get ? false : false;
    }
    $level = $state->obStack[\array_key_last($state->obStack)];
    $index = \count($state->obStack) - 1;
    if (!($level->flags & $requiredFlag)) {
        \trigger_error(\sprintf('%s(): Failed to %s buffer of %s (%d)', $function, $gatedVerb, $level->name, $index), \E_USER_NOTICE);

        return $get ? $level->buffer : false;
    }
    $captured = $level->buffer;
    invokeTopLevel($state, $op, $pop);

    return $get ? $captured : true;
}

function ob_get_status(bool $full_status = false): array
{
    $state = currentRequestState();
    if (null === $state) {
        $statuses = nativeStatusWithoutRouter();

        return $full_status ? $statuses : ([] === $statuses ? [] : $statuses[\array_key_last($statuses)]);
    }
    if ([] === $state->obStack) {
        return [];
    }
    $statuses = [];
    foreach ($state->obStack as $index => $level) {
        $statuses[] = [
            'name' => $level->name,
            'type' => $level->hasCallback ? 1 : 0,
            'flags' => $level->flags | ($level->hasCallback ? 1 : 0),
            'level' => $index,
            'chunk_size' => $level->chunkSize,
            'buffer_size' => 16384,
            'buffer_used' => \strlen($level->buffer),
        ];
    }

    return $full_status ? $statuses : $statuses[\array_key_last($statuses)];
}

function ob_list_handlers(): array
{
    $state = currentRequestState();
    if (null === $state) {
        return \array_column(nativeStatusWithoutRouter(), 'name');
    }

    return \array_map(static fn (ObLevel $level): string => $level->name, $state->obStack);
}

function ob_implicit_flush(bool $enable = true): void
{
    $state = currentRequestState();
    if (null === $state) {
        \ob_implicit_flush($enable);

        return;
    }
    $state->implicitFlush = $enable;
}

function flush(): void
{
    \flush();
    $state = currentRequestState();
    if (null !== $state) {
        // Confirmed empirically (php -S): flush() sends the response head even with nothing
        // buffered yet -- the same as the first real byte of output would.
        sendHeadersIfNeeded($state, false);
        pokeSapiFlush($state);
    }
}
