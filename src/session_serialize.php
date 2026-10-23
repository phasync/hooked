<?php

namespace phasync\hooked;

/**
 * Pure-PHP reimplementations of `session.serialize_handler`'s three built-in formats (`php`,
 * `php_serialize`, `php_binary`; confirmed empirically byte-for-byte against
 * `ext/session/session.c`'s `PS_SERIALIZER_ENCODE_FUNC`/`_DECODE_FUNC(...)`), used instead of
 * native `session_encode()`/`session_decode()` because those require an *active* native session
 * (confirmed empirically: "Cannot encode non-existent session") -- which this package's own
 * `sapi()` sessions deliberately never make real (see `session_functions.php`'s own docblock for
 * why: the engine's session module is process-global, not per-`\Scope`).
 *
 * @internal
 */

/** `session.serialize_handler` names this package implements. */
const SESSION_SERIALIZERS = ['php', 'php_serialize', 'php_binary'];

/**
 * Encodes `$data` (`$_SESSION`'s contents) the way `$serializer` would. `null` for an unsupported
 * serializer (never native's three, never a userland one registered via
 * `session.serialize_handler`'s own extension mechanism -- see the README's "Deviations" section).
 */
function sessionEncode(array $data, string $serializer): ?string
{
    return match ($serializer) {
        'php_serialize' => \serialize($data),
        'php_binary' => sessionEncodePhpBinary($data),
        'php' => sessionEncodePhp($data),
        default => null,
    };
}

/**
 * Decodes `$raw` the way `$serializer` would, into `$_SESSION`'s shape: `[]` on empty input or a
 * decode failure (confirmed empirically: native always ends with an array, never leaves the
 * previous contents or anything else on failure), the decoded array otherwise. `null` for an
 * unsupported serializer, same as {@see sessionEncode()}.
 */
function sessionDecode(string $raw, string $serializer): ?array
{
    if ('' === $raw) {
        return [];
    }

    return match ($serializer) {
        'php_serialize' => sessionDecodePhpSerialize($raw),
        'php_binary' => sessionDecodePhpBinary($raw),
        'php' => sessionDecodePhp($raw),
        default => null,
    };
}

function sessionDecodePhpSerialize(string $raw): array
{
    $value = @\unserialize($raw, ['allowed_classes' => true]);

    return \is_array($value) ? $value : [];
}

/** `key|serialize(value)key2|serialize(value2)...`, concatenated with no separator between entries. */
function sessionEncodePhp(array $data): string
{
    $buf = '';
    foreach ($data as $key => $value) {
        $key = (string) $key;
        if (\str_contains($key, '|')) {
            \trigger_error(\sprintf('Failed to write session data. Data contains invalid key "%s"', $key), \E_USER_WARNING);

            return '';
        }
        $buf .= $key . '|' . \serialize($value);
    }

    return $buf;
}

function sessionDecodePhp(string $raw): array
{
    $result = [];
    $len = \strlen($raw);
    $p = 0;
    while ($p < $len) {
        $bar = \strpos($raw, '|', $p);
        if (false === $bar) {
            return $result; // malformed trailing bytes: native stops and keeps what it already parsed
        }
        $key = \substr($raw, $p, $bar - $p);
        [$value, $consumed] = unserializeOne(\substr($raw, $bar + 1));
        if (-1 === $consumed) {
            return $result;
        }
        $result[$key] = $value;
        $p = $bar + 1 + $consumed;
    }

    return $result;
}

/** One length-prefixed key (a single byte, 0-127) followed by `serialize(value)`, repeated. */
function sessionEncodePhpBinary(array $data): string
{
    $buf = '';
    foreach ($data as $key => $value) {
        $key = (string) $key;
        if (\strlen($key) > 127) {
            continue; // native silently skips a key this long (PS_BIN_MAX, confirmed empirically)
        }
        $buf .= \chr(\strlen($key)) . $key . \serialize($value);
    }

    return $buf;
}

function sessionDecodePhpBinary(string $raw): array
{
    $result = [];
    $len = \strlen($raw);
    $p = 0;
    while ($p < $len) {
        $nameLen = \ord($raw[$p]) & 0x7F;
        $keyStart = $p + 1;
        if ($keyStart + $nameLen > $len) {
            return $result;
        }
        $key = \substr($raw, $keyStart, $nameLen);
        [$value, $consumed] = unserializeOne(\substr($raw, $keyStart + $nameLen));
        if (-1 === $consumed) {
            return $result;
        }
        $result[$key] = $value;
        $p = $keyStart + $nameLen + $consumed;
    }

    return $result;
}

/**
 * Unserializes exactly one value from the start of `$buffer`, and how many bytes it took --
 * `unserialize()` itself has no public way to report that, but it reliably emits
 * `"unserialize(): Extra data starting at offset %d of %d bytes"` when given trailing bytes after
 * a complete value (confirmed empirically, stable wording across supported PHP versions): the
 * offset in that message *is* the answer. No warning at all means the whole buffer was consumed.
 * `[null, -1]` on genuine failure (malformed data): native's own `false` return from
 * `php_var_unserialize()`, disambiguated from a legitimately encoded `false` value by checking
 * for its exact serialized form, `"b:0;"`, at the start of `$buffer`.
 *
 * @return array{0: mixed, 1: int} [value, bytes consumed] or `[null, -1]` on failure
 */
function unserializeOne(string $buffer): array
{
    $offset = null;
    \set_error_handler(static function (int $errno, string $message) use (&$offset): bool {
        if (1 === \preg_match('/^unserialize\(\): Extra data starting at offset (\d+) of \d+ bytes$/', $message, $m)) {
            $offset = (int) $m[1];
        }

        return true; // every unserialize() warning is expected noise here, including malformed data
    });
    try {
        $value = \unserialize($buffer, ['allowed_classes' => true]);
    } finally {
        \restore_error_handler();
    }
    if (false === $value && !\str_starts_with($buffer, 'b:0;')) {
        return [null, -1];
    }

    return [$value, $offset ?? \strlen($buffer)];
}
