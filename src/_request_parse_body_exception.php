<?php

/**
 * A polyfill of PHP 8.4's {@see \RequestParseBodyException}, declared only when it doesn't already
 * exist (PHP < 8.4): {@see \phasync\hooked\request_parse_body()} throws it exactly the way the
 * native function does, on every supported PHP version this package targets (>= 8.1). The same
 * `class_exists()` guard a Composer "files" entry's declaration uses to tolerate a second load.
 *
 * @internal
 */
namespace {
    if (!\class_exists('RequestParseBodyException', false)) {
        class RequestParseBodyException extends \Exception
        {
        }
    }
}
