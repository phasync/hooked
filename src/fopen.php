<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \fopen()}: maps `'php://input'` (case-insensitively, the whole
 * `$filename`, per the contract) inside a request to a fresh handle onto
 * {@see openInputStream()}'s copy of `$sapi->input()`, read fully once and cached
 * ({@see ensureInputLoaded()}) so every `fopen('php://input')` call -- PHP allows more than one,
 * each independently readable from the start, confirmed empirically -- gets its own.
 *
 * Every other path, and every call outside a request, is the native function, unchanged: this is
 * not one of this package's cooperative-waiting replacements (rule 2/3 of the README do not apply
 * here -- opening a path is not what blocks), only a request-local reinterpretation of one specific
 * stream name.
 */
function fopen(string $filename, string $mode, bool $use_include_path = false, $context = null)
{
    if (isPhpInputPath($filename)) {
        $state = currentRequestState();
        if (null !== $state) {
            return openInputStream($state);
        }
    }

    return \fopen($filename, $mode, $use_include_path, $context);
}
