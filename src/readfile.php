<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \readfile()}: `'php://input'` inside a request echoes
 * {@see ensureInputLoaded()}'s cached copy of the body (through the normal output path, so it is
 * subject to the request's own output buffering like any other output) and returns its length.
 * Every other path, and every call outside a request, is the native function, unchanged -- see
 * {@see \phasync\hooked\fopen()}'s docblock.
 */
function readfile(string $filename, bool $use_include_path = false, $context = null): int|false
{
    if (isPhpInputPath($filename)) {
        $state = currentRequestState();
        if (null !== $state) {
            $body = ensureInputLoaded($state);
            echo $body;

            return \strlen($body);
        }
    }

    return \readfile($filename, $use_include_path, $context);
}
