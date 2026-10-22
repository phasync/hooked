<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \request_parse_body()} (PHP 8.4+ natively; this package
 * implements it on every PHP version it targets, >= 8.1 -- see
 * {@see \phasync\hooked\_request_parse_body_exception.php}). `application/x-www-form-urlencoded`
 * via `parse_str()`'s own decoding and array-key rules; `multipart/form-data` via
 * {@see parseMultipartBody()}. Content type and length come from `$sapi->request_info()`
 * ({@see requestInfo()}); the body itself from {@see ensureInputLoaded()}, the same cached copy
 * `php://input` reads use.
 *
 * Outside a request: native (PHP >= 8.4) or a direct re-implementation of the same algorithm on
 * the real superglobals' saved/restored values (PHP < 8.4 has no native function to fall back to
 * at all, so this package's own parser runs there unconditionally, inside a request or not).
 */
function request_parse_body(?array $options = null): array
{
    $state = currentRequestState();
    if (null === $state) {
        if (\function_exists('request_parse_body')) {
            return \request_parse_body($options);
        }
        $contentType = $_SERVER['CONTENT_TYPE'] ?? null;
        if (null === $contentType || '' === $contentType) {
            throw new \RequestParseBodyException('Request does not provide a content type');
        }
        $body = (string) \file_get_contents('php://input');

        return parseBodyByContentType($contentType, $body, $options ?? []);
    }
    $info = requestInfo($state);
    $contentType = $info['content_type'] ?? null;
    if (null === $contentType || '' === $contentType) {
        throw new \RequestParseBodyException('Request does not provide a content type');
    }
    $body = ensureInputLoaded($state);

    return parseBodyByContentType($contentType, $body, $options ?? [], $state);
}

function parseBodyByContentType(string $contentType, string $body, array $options, ?RequestState $state = null): array
{
    if (\preg_match('#^application/x-www-form-urlencoded\b#i', $contentType)) {
        return parseUrlencodedBody($body, $options);
    }
    if (\preg_match('#^multipart/form-data\b#i', $contentType)) {
        return parseMultipartBody($contentType, $body, $options, $state);
    }

    throw new \RequestParseBodyException(\sprintf('Content-Type "%s" is not supported', $contentType));
}

/** `application/x-www-form-urlencoded`: `parse_str()`'s own per-pair decoding and array rules. */
function parseUrlencodedBody(string $body, array $options): array
{
    $postMax = resolveSizeOption($options, 'post_max_size', 'post_max_size');
    if ($postMax > 0 && \strlen($body) > $postMax) {
        \trigger_error(\sprintf('POST Content-Length of %d bytes exceeds the limit of %d bytes', \strlen($body), $postMax), \E_USER_WARNING);

        return [[], []];
    }
    $maxVars = resolveIntOption($options, 'max_input_vars', 'max_input_vars');
    $post = [];
    $count = 0;
    foreach (\explode('&', $body) as $pair) {
        if ('' === $pair) {
            continue;
        }
        if ($count >= $maxVars) {
            \trigger_error(\sprintf('Input variables exceeded %d. To increase the limit change max_input_vars in php.ini.', $maxVars), \E_USER_WARNING);
            break;
        }
        $eq = \strpos($pair, '=');
        $key = \urldecode(false === $eq ? $pair : \substr($pair, 0, $eq));
        $value = \urldecode(false === $eq ? '' : \substr($pair, $eq + 1));
        assignNested($post, $key, $value);
        ++$count;
    }

    return [$post, []];
}

/**
 * `multipart/form-data`, parsed per RFC 2388: parts are split on `--{boundary}`, each part's
 * headers (`Content-Disposition`, `Content-Type`) parsed, and routed by whether
 * `Content-Disposition` has a `filename` to `$files` or `$post`. Nested array names
 * (`name="a[b][]"`) use the same {@see assignNested()} rules as the urlencoded parser; a file's
 * five (six, with `full_path`) fields are inserted as one extra, literal path segment right after
 * the name's own first (bracket-free) segment ({@see uploadFieldName()}) -- the same shape PHP's
 * own nested `$_FILES` uses, confirmed empirically (`name="pics[0]"` -> `$_FILES['pics']['name'][0]`).
 *
 * Deviations (see the README): no RFC 2231 (`filename*=`) decoding; `full_path` always equals
 * `name` (PHP sets a distinct value only for a directory upload, which needs a client-specific
 * convention this parser does not special-case); `max_multipart_body_parts` is honoured but has no
 * `php.ini` default to fall back to, so it is unlimited unless given in `$options`.
 */
function parseMultipartBody(string $contentType, string $body, array $options, ?RequestState $state): array
{
    if (!\preg_match('/boundary\s*=\s*(?:"([^"]+)"|([^\s;]+))/i', $contentType, $m)) {
        return [[], []];
    }
    $boundary = '' !== ($m[1] ?? '') ? $m[1] : $m[2];
    $delimiter = '--' . $boundary;
    $postMax = resolveSizeOption($options, 'post_max_size', 'post_max_size');
    if ($postMax > 0 && \strlen($body) > $postMax) {
        \trigger_error(\sprintf('POST Content-Length of %d bytes exceeds the limit of %d bytes', \strlen($body), $postMax), \E_USER_WARNING);

        return [[], []];
    }
    $maxVars = resolveIntOption($options, 'max_input_vars', 'max_input_vars');
    $maxFiles = resolveIntOption($options, 'max_file_uploads', 'max_file_uploads');
    $maxParts = resolveIntOption($options, 'max_multipart_body_parts', null, \PHP_INT_MAX);
    $uploadMaxFilesize = resolveSizeOption($options, 'upload_max_filesize', 'upload_max_filesize');

    $post = [];
    $files = [];
    $fieldCount = 0;
    $fileCount = 0;
    $partCount = 0;
    $rawParts = \explode($delimiter, $body);
    // The first element is the preamble (before the first boundary); the last, after "--" (the
    // closing delimiter), is the epilogue. Both are discarded, same as the native parser.
    $parts = \array_slice($rawParts, 1, -1);
    foreach ($parts as $raw) {
        if (\str_starts_with($raw, '--')) {
            break; // the closing "--boundary--" reached early (no epilogue text after it)
        }
        if ($partCount >= $maxParts) {
            \trigger_error(\sprintf('Multipart body parts exceeded %d. To increase the limit change max_multipart_body_parts in php.ini.', $maxParts), \E_USER_WARNING);
            break;
        }
        ++$partCount;
        $part = \ltrim($raw, "\r\n");
        $part = \substr($part, 0, \strlen($part) - (\str_ends_with($part, "\r\n") ? 2 : 0));
        $sep = \strpos($part, "\r\n\r\n");
        $headerBlock = false !== $sep ? \substr($part, 0, $sep) : $part;
        $content = false !== $sep ? \substr($part, $sep + 4) : '';
        $headers = parseMultipartHeaders($headerBlock);
        $disposition = $headers['content-disposition'] ?? '';
        if (!\preg_match('/name="((?:[^"\\\\]|\\\\.)*)"/', $disposition, $nameMatch)) {
            continue;
        }
        $name = \stripcslashes($nameMatch[1]);
        $hasFilename = \preg_match('/filename="((?:[^"\\\\]|\\\\.)*)"/', $disposition, $fileMatch);
        if ($hasFilename) {
            $filename = \stripcslashes($fileMatch[1]);
            if ('' === $filename) {
                // An empty-filename file input with nothing chosen: PHP still reports the field,
                // with UPLOAD_ERR_NO_FILE, confirmed native behaviour.
                if ($fileCount >= $maxFiles) {
                    \trigger_error('Maximum number of allowed files has been exceeded', \E_USER_WARNING);

                    continue;
                }
                ++$fileCount;
                addUploadedFile($files, $name, '', '', '', \UPLOAD_ERR_NO_FILE, 0, null);

                continue;
            }
            if ($fileCount >= $maxFiles) {
                \trigger_error('Maximum number of allowed files has been exceeded', \E_USER_WARNING);

                continue;
            }
            ++$fileCount;
            $mimeType = $headers['content-type'] ?? 'application/octet-stream';
            if ($uploadMaxFilesize > 0 && \strlen($content) > $uploadMaxFilesize) {
                addUploadedFile($files, $name, $filename, $mimeType, '', \UPLOAD_ERR_INI_SIZE, 0, null);

                continue;
            }
            $tmpPath = \tempnam(\sys_get_temp_dir(), 'php');
            \file_put_contents($tmpPath, $content);
            if (null !== $state) {
                $state->tempFiles[] = $tmpPath;
                $state->uploadedFiles[$tmpPath] = true;
            }
            addUploadedFile($files, $name, $filename, $mimeType, $tmpPath, \UPLOAD_ERR_OK, \strlen($content), $filename);

            continue;
        }
        if ($fieldCount >= $maxVars) {
            \trigger_error(\sprintf('Input variables exceeded %d. To increase the limit change max_input_vars in php.ini.', $maxVars), \E_USER_WARNING);

            continue;
        }
        ++$fieldCount;
        assignNested($post, $name, $content);
    }

    return [$post, $files];
}

/** @return array<string, string> lowercase header name => value, for one multipart part. */
function parseMultipartHeaders(string $block): array
{
    $headers = [];
    foreach (\preg_split('/\r\n/', \trim($block, "\r\n")) as $line) {
        $colon = \strpos($line, ':');
        if (false === $colon) {
            continue;
        }
        $headers[\strtolower(\trim(\substr($line, 0, $colon)))] = \trim(\substr($line, $colon + 1));
    }

    return $headers;
}

/**
 * Inserts one uploaded file's five fields (six with `full_path`) into `$files`, at the path
 * {@see uploadFieldName()} builds for each -- the same nested shape a real `$_FILES` has.
 */
function addUploadedFile(array &$files, string $name, string $filename, string $type, string $tmpName, int $error, int $size, ?string $fullPath): void
{
    assignNested($files, uploadFieldName($name, 'name'), $filename);
    assignNested($files, uploadFieldName($name, 'full_path'), $fullPath ?? $filename);
    assignNested($files, uploadFieldName($name, 'type'), $type);
    assignNested($files, uploadFieldName($name, 'tmp_name'), $tmpName);
    assignNested($files, uploadFieldName($name, 'error'), $error);
    assignNested($files, uploadFieldName($name, 'size'), $size);
}

/**
 * `$_FILES`'s nested shape: the field name (`'name'`, `'tmp_name'`, ...) is inserted as one extra,
 * literal bracket segment right after `$original`'s own first (bracket-free) segment --
 * `uploadFieldName('pics[0]', 'name') === 'pics[name][0]'`, confirmed empirically to match native
 * `$_FILES['pics']['name'][0]`; `uploadFieldName('avatar', 'name') === 'avatar[name]'`, matching the
 * flat `$_FILES['avatar']['name']` shape for a single, unnested file field.
 */
function uploadFieldName(string $original, string $field): string
{
    $bracket = \strpos($original, '[');
    if (false === $bracket) {
        return $original . '[' . $field . ']';
    }

    return \substr($original, 0, $bracket) . '[' . $field . ']' . \substr($original, $bracket);
}

/**
 * Builds `$name`'s value into `$array`, following PHP's own bracket-array convention
 * (`parse_str()`'s, and `$_FILES`'/`$_POST`'s): `a` is a plain key; `a[]` appends at the next
 * integer index; `a[k]` sets (or descends into) key `k`; brackets nest to any depth. A name whose
 * brackets don't balance (`a[b`, unbalanced) is not array syntax at all: the *whole* string,
 * brackets included, becomes one literal top-level key, same as native `parse_str()`.
 */
function assignNested(array &$array, string $name, mixed $value): void
{
    if (!\preg_match('/^([^\[\]]*)((?:\[[^\[\]]*\])*)$/', $name, $m) || '' === $m[1]) {
        $array[$name] = $value;

        return;
    }
    [, $base, $bracketPart] = $m;
    \preg_match_all('/\[([^\[\]]*)\]/', $bracketPart, $mm);
    $keys = $mm[1];
    if ([] === $keys) {
        $array[$base] = $value;

        return;
    }
    if (!isset($array[$base]) || !\is_array($array[$base])) {
        $array[$base] = [];
    }
    $cursor = &$array[$base];
    $last = \array_key_last($keys);
    foreach ($keys as $i => $key) {
        if ($i === $last) {
            if ('' === $key) {
                $cursor[] = $value;
            } else {
                $cursor[$key] = $value;
            }

            return;
        }
        if ('' === $key) {
            $cursor[] = [];
            $key = \array_key_last($cursor);
        } elseif (!isset($cursor[$key]) || !\is_array($cursor[$key])) {
            $cursor[$key] = [];
        }
        $cursor = &$cursor[$key];
    }
}

/** An `$options[$key]` (checked case-insensitively, like native), an ini quantity string or int. */
function resolveIntOption(array $options, string $key, ?string $iniName, int $default = 0): int
{
    foreach ($options as $k => $v) {
        if (0 === \strcasecmp((string) $k, $key)) {
            return parseIniQuantity($v);
        }
    }

    return null !== $iniName ? parseIniQuantity(\ini_get($iniName)) : $default;
}

/** Same as {@see resolveIntOption()}, named for the size-like options (`post_max_size`, ...). */
function resolveSizeOption(array $options, string $key, string $iniName): int
{
    return resolveIntOption($options, $key, $iniName);
}

/**
 * A quantity as `php.ini` parses it: a plain integer, or one followed by `K`/`M`/`G`
 * (case-insensitive, base 1024) -- `zend_ini_parse_quantity()`'s own rule, not reachable from
 * userland, reimplemented here for `$options`' string form.
 */
function parseIniQuantity(int|string $value): int
{
    if (\is_int($value)) {
        return $value;
    }
    $value = \trim($value);
    if ('' === $value) {
        return 0;
    }
    if (\preg_match('/^(-?\d+)\s*([KMG])?$/i', $value, $m)) {
        $n = (int) $m[1];

        return match (\strtoupper($m[2] ?? '')) {
            'K' => $n * 1024,
            'M' => $n * 1024 * 1024,
            'G' => $n * 1024 * 1024 * 1024,
            default => $n,
        };
    }

    return (int) $value;
}

/**
 * Cooperative replacement for {@see \is_uploaded_file()}: true for a `tmp_name`
 * {@see \phasync\hooked\request_parse_body()} created for the *current* request
 * ({@see RequestState::$uploadedFiles}), matching native semantics (only files from *this*
 * request's own upload are accepted, never an arbitrary path). Outside a request: native.
 */
function is_uploaded_file(string $filename): bool
{
    $state = currentRequestState();
    if (null === $state) {
        return \is_uploaded_file($filename);
    }

    return isset($state->uploadedFiles[$filename]);
}

/**
 * Cooperative replacement for {@see \move_uploaded_file()}: only moves a file
 * {@see \phasync\hooked\is_uploaded_file()} (this request's own) accepts, exactly like native;
 * removes it from {@see RequestState::$tempFiles} on success, so the request's own cleanup does
 * not try to delete a file that no longer exists at that path. Outside a request: native.
 */
function move_uploaded_file(string $from, string $to): bool
{
    $state = currentRequestState();
    if (null === $state) {
        return \move_uploaded_file($from, $to);
    }
    if (!isset($state->uploadedFiles[$from])) {
        return false;
    }
    if (!@\rename($from, $to)) {
        return false;
    }
    unset($state->uploadedFiles[$from]);
    $state->tempFiles = \array_values(\array_filter($state->tempFiles, static fn (string $path): bool => $path !== $from));

    return true;
}
