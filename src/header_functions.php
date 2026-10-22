<?php

namespace phasync\hooked;

/**
 * Cooperative replacements for PHP's response-header functions.
 *
 * Outside a request: every one calls the native function with the same arguments and returns its
 * result unchanged. Inside one ({@see \phasync\hooked\sapi()}), they read and write
 * {@see RequestState::$status}, `$statusLine`, `$headerLines`, `$headersSent` and
 * `$headerCallback}` instead of PHP's real `SG(sapi_headers)` -- reimplementing `main/SAPI.c`'s
 * `sapi_header_op()` and `ext/standard/head.c`'s `php_setcookie()`, confirmed empirically (`php -S`,
 * which -- unlike the CLI SAPI, which drops every header silently -- actually has headers: see
 * this package's README) to match native byte for byte for every case covered here.
 */

/**
 * `header()`. `$response_code`, when given, always wins last (confirmed empirically: it overrides
 * even the status `'Location'`'s own 302/303-implying logic would otherwise have set), matching
 * `sapi_header_op()`'s own order. `'Location'` implying a redirect status is simplified to always
 * `302` (confirmed native sometimes uses `303` instead, based on the request's protocol version and
 * method -- information this package's `$sapi` contract does not expose; see the README's
 * "Deviations" section).
 */
function header(string $header, bool $replace = true, int $response_code = 0): void
{
    $state = currentRequestState();
    if (null === $state) {
        \header($header, $replace, $response_code);

        return;
    }
    if ($state->headersSent) {
        headersSentWarning($state, 'header');

        return;
    }
    $line = \rtrim($header, " \t\r\n\0\x0B");
    if ('' === $line) {
        return;
    }
    if (\preg_match('/[\r\n\0]/', $line)) {
        \trigger_error('Header may not contain more than a single header, new line detected', \E_USER_WARNING);

        return;
    }
    if (\strlen($line) >= 5 && 0 === \strncasecmp($line, 'HTTP/', 5)) {
        $state->statusLine = $line;
        $code = extractResponseCode($line);
        if ($code !== $state->status) {
            $state->status = $code;
        }

        return;
    }
    $colon = \strpos($line, ':');
    if (false !== $colon) {
        $name = \trim(\substr($line, 0, $colon));
        if (0 === \strcasecmp($name, 'Location')) {
            if ($state->status < 300 || $state->status > 399) {
                if (201 !== $state->status) {
                    $state->status = 302;
                }
            }
        } elseif (0 === \strcasecmp($name, 'WWW-Authenticate')) {
            $state->status = 401;
        }
    }
    if ($replace && false !== $colon) {
        $name = \trim(\substr($line, 0, $colon));
        $state->headerLines = \array_values(\array_filter(
            $state->headerLines,
            static fn (string $existing): bool => 0 !== \strcasecmp(\trim(\substr($existing, 0, \strpos($existing, ':') ?: \strlen($existing))), $name)
        ));
    }
    $state->headerLines[] = $line;
    if (0 !== $response_code) {
        $state->status = $response_code;
    }
}

/** `sapi_extract_response_code()`: the number after the first run of one-or-more spaces, or `200`. */
function extractResponseCode(string $line): int
{
    for ($i = 0, $len = \strlen($line); $i < $len; ++$i) {
        if (' ' === $line[$i] && ($i + 1 >= $len || ' ' !== $line[$i + 1])) {
            return (int) \substr($line, $i + 1);
        }
    }

    return 200;
}

function header_remove(?string $name = null): void
{
    $state = currentRequestState();
    if (null === $state) {
        \header_remove($name);

        return;
    }
    if ($state->headersSent) {
        headersSentWarning($state, 'header_remove');

        return;
    }
    if (null === $name) {
        $state->headerLines = [];

        return;
    }
    if (\str_contains($name, ':')) {
        \trigger_error('Header to delete may not contain colon.', \E_USER_WARNING);

        return;
    }
    $state->headerLines = \array_values(\array_filter(
        $state->headerLines,
        static fn (string $existing): bool => 0 !== \strcasecmp(\trim(\substr($existing, 0, \strpos($existing, ':') ?: \strlen($existing))), $name)
    ));
}

function headers_list(): array
{
    $state = currentRequestState();
    if (null === $state) {
        return \headers_list();
    }

    return $state->headerLines;
}

function headers_sent(&$filename = null, &$line = null): bool
{
    $state = currentRequestState();
    if (null === $state) {
        return \headers_sent($filename, $line);
    }
    $filename = $state->headersSent ? $state->headersSentFile : '';
    $line = $state->headersSent ? $state->headersSentLine : 0;

    return $state->headersSent;
}

function http_response_code(int $response_code = 0): int|bool
{
    $state = currentRequestState();
    if (null === $state) {
        return \http_response_code($response_code);
    }
    if (0 !== $response_code) {
        if ($state->headersSent) {
            headersSentWarning($state, 'http_response_code', 'Cannot set response code');

            return false;
        }
        if (null !== $state->statusLine) {
            \trigger_error("Calling http_response_code() after header('HTTP/...') has no effect", \E_USER_WARNING);
        }
        $old = $state->status;
        $state->status = $response_code;

        return 0 !== $old ? $old : true;
    }

    return 0 !== $state->status ? $state->status : false;
}

function setcookie(string $name, string $value = '', array|int $expires_or_options = 0, string $path = '', string $domain = '', bool $secure = false, bool $httponly = false): bool
{
    return setCookieCommon('setcookie', true, ...\func_get_args());
}

function setrawcookie(string $name, string $value = '', array|int $expires_or_options = 0, string $path = '', string $domain = '', bool $secure = false, bool $httponly = false): bool
{
    return setCookieCommon('setrawcookie', false, ...\func_get_args());
}

/**
 * `php_setcookie_common()`: shared by {@see \phasync\hooked\setcookie()} and
 * {@see \phasync\hooked\setrawcookie()}, which differ only in whether `$value` is
 * `rawurlencode()`d (confirmed empirically: `%20` for a space, not `+`) and, so, in whether
 * `$value` itself may contain the characters that would make the result ambiguous.
 */
function setCookieCommon(string $function, bool $urlEncode, string $name, string $value = '', array|int $expiresOrOptions = 0, string $path = '', string $domain = '', bool $secure = false, bool $httponly = false): bool
{
    $state = currentRequestState();
    if (null === $state) {
        return $urlEncode
            ? \setcookie($name, $value, $expiresOrOptions, $path, $domain, $secure, $httponly)
            : \setrawcookie($name, $value, $expiresOrOptions, $path, $domain, $secure, $httponly);
    }
    if ($state->headersSent) {
        headersSentWarning($state, $function);

        return false;
    }
    $illegal = "=,; \t\r\n\013\014";
    if ('' === $name) {
        throw new \ValueError("{$function}(): Argument #1 (\$name) cannot be empty");
    }
    if (\strpbrk($name, $illegal) !== false) {
        throw new \ValueError("{$function}(): Argument #1 (\$name) cannot contain \"=\", \",\", \";\", \" \", \"\\t\", \"\\r\", \"\\n\", \"\\013\", or \"\\014\"");
    }
    if (!$urlEncode && '' !== $value && \strpbrk($value, ",; \t\r\n\013\014") !== false) {
        throw new \ValueError("{$function}(): Argument #2 (\$value) cannot contain \",\", \";\", \" \", \"\\t\", \"\\r\", \"\\n\", \"\\013\", or \"\\014\"");
    }
    $expires = 0;
    $samesite = '';
    $partitioned = false;
    if (\is_array($expiresOrOptions)) {
        foreach ($expiresOrOptions as $key => $optionValue) {
            match (\strtolower((string) $key)) {
                'expires' => $expires = (int) $optionValue,
                'path' => $path = (string) $optionValue,
                'domain' => $domain = (string) $optionValue,
                'secure' => $secure = (bool) $optionValue,
                'httponly' => $httponly = (bool) $optionValue,
                'samesite' => $samesite = (string) $optionValue,
                'partitioned' => $partitioned = (bool) $optionValue,
                default => throw new \ValueError("{$function}(): option \"{$key}\" is invalid"),
            };
        }
    } else {
        $expires = $expiresOrOptions;
    }
    if (\strpbrk($path, ",; \t\r\n\013\014") !== false) {
        throw new \ValueError("{$function}(): \"path\" option cannot contain \",\", \";\", \" \", \"\\t\", \"\\r\", \"\\n\", \"\\013\", or \"\\014\"");
    }
    if (\strpbrk($domain, ",; \t\r\n\013\014") !== false) {
        throw new \ValueError("{$function}(): \"domain\" option cannot contain \",\", \";\", \" \", \"\\t\", \"\\r\", \"\\n\", \"\\013\", or \"\\014\"");
    }
    if ($partitioned && !$secure) {
        throw new \ValueError("{$function}(): \"partitioned\" option cannot be used without \"secure\" option");
    }

    $line = 'Set-Cookie: ' . $name . '=';
    if ('' === $value) {
        $line .= 'deleted; expires=Thu, 01 Jan 1970 00:00:01 GMT; Max-Age=0';
    } else {
        $line .= $urlEncode ? \rawurlencode($value) : $value;
        if ($expires > 0) {
            $line .= '; expires=' . \gmdate('D, d M Y H:i:s', $expires) . ' GMT';
            $line .= '; Max-Age=' . \max(0, $expires - \time());
        }
    }
    if ('' !== $path) {
        $line .= '; path=' . $path;
    }
    if ('' !== $domain) {
        $line .= '; domain=' . $domain;
    }
    if ($secure) {
        $line .= '; secure';
    }
    if ($httponly) {
        $line .= '; HttpOnly';
    }
    if ('' !== $samesite) {
        $line .= '; SameSite=' . $samesite;
    }
    if ($partitioned) {
        $line .= '; Partitioned';
    }
    $state->headerLines[] = $line;

    return true;
}

/**
 * `header_register_callback()`. The callback is one-shot, run (and cleared) just before headers
 * are sent, from {@see sendHeadersIfNeeded()}.
 */
function header_register_callback(callable $callback): bool
{
    $state = currentRequestState();
    if (null === $state) {
        return \header_register_callback($callback);
    }
    if ($state->headersSent) {
        return false;
    }
    $state->headerCallback = \Closure::fromCallable($callback);

    return true;
}

/** `sapi_module.header_handler` already rejected: "Cannot modify header information - ..." */
function headersSentWarning(RequestState $state, string $function, string $verb = 'Cannot modify header information'): void
{
    $message = '' !== $state->headersSentFile
        ? \sprintf('%s(): %s - headers already sent (output started at %s:%d)', $function, $verb, $state->headersSentFile, $state->headersSentLine)
        : \sprintf('%s(): %s - headers already sent', $function, $verb);
    \trigger_error($message, \E_USER_WARNING);
}
