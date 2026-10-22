<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \file_get_contents()}: `'php://input'` inside a request is
 * {@see ensureInputLoaded()}'s cached copy of the body, with `$offset`/`$length` applied the same
 * way the native function applies them to any seekable source (confirmed empirically: a negative
 * `$offset` counts from the end, same as `substr()`). Every other path, and every call outside a
 * request, is the native function, unchanged -- see {@see \phasync\hooked\fopen()}'s docblock.
 */
function file_get_contents(string $filename, bool $use_include_path = false, $context = null, int $offset = 0, ?int $length = null): string|false
{
    if (isPhpInputPath($filename)) {
        $state = currentRequestState();
        if (null !== $state) {
            $body = ensureInputLoaded($state);

            return null === $length ? \substr($body, $offset) : \substr($body, $offset, $length);
        }
    }

    return \file_get_contents($filename, $use_include_path, $context, $offset, $length);
}
