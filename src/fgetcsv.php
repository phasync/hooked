<?php

namespace phasync\hooked;

/**
 * Cooperative replacement for {@see \fgetcsv()}.
 *
 * Reads whole lines with this package's own (cooperative, timeout-aware) `fgets()`, accumulating
 * more of them while a quoted field is still open -- an odd number of unescaped `$enclosure`
 * characters means the line ended inside one -- and once balanced (or at EOF), parses the
 * complete accumulated text with {@see \str_getcsv()}, which applies the exact same parsing
 * rules the native function does (confirmed empirically: `str_getcsv()` on one line's raw text,
 * trailing newline included, matches `fgetcsv()` reading that same line, including the `[null]`
 * it both give for a blank line).
 *
 * `fgetcsv()`'s own `$length` is a per-line cap (confirmed by its documentation: it must exceed
 * the longest *line*, not the longest record), so it is passed to each `fgets()` call unchanged,
 * not reduced across them the way `fgets()` reduces its own `$length` across multiple socket
 * reads for a single line.  A `$length` of `0` means "no cap" to `fgetcsv()`, same as omitting
 * it, but means something else to `fgets()` ({@see \phasync\hooked\fgets()}'s own `$length - 1`
 * convention), so `0`/`null` both become `null` before being handed to `fgets()`.
 */
function fgetcsv(mixed $stream, ?int $length = null, string $separator = ',', string $enclosure = '"', string $escape = '\\'): array|false
{
    if (!inCoroutine() || streamNeverBlocks($stream)) {
        return \fgetcsv($stream, $length, $separator, $enclosure, $escape);
    }

    $fgetsLength = (null === $length || 0 === $length) ? null : $length;

    $record = fgets($stream, $fgetsLength);
    if (false === $record) {
        return false;
    }

    while (
        '' !== $enclosure
        && 1 === countUnescapedEnclosures($record, $enclosure, $escape) % 2
        && !\feof($stream)
    ) {
        $more = fgets($stream, $fgetsLength);
        if (false === $more) {
            break;
        }
        $record .= $more;
    }

    return \str_getcsv($record, $separator, $enclosure, $escape);
}

/**
 * Counts `$enclosure` characters in `$text` that are not immediately preceded by `$escape`
 * (an escaped enclosure, e.g. `\"`, is a literal character, not a field boundary). An odd count
 * means `$text` ends inside an open quoted field.
 *
 * Not a full CSV parser -- {@see \str_getcsv()} is what actually parses the finished record --
 * just enough to decide whether {@see \phasync\hooked\fgetcsv()} needs to read another line.
 */
function countUnescapedEnclosures(string $text, string $enclosure, string $escape): int
{
    $count = 0;
    $length = \strlen($text);
    for ($i = 0; $i < $length; ++$i) {
        if ($text[$i] === $enclosure && !('' !== $escape && $i > 0 && $text[$i - 1] === $escape)) {
            ++$count;
        }
    }

    return $count;
}
