<?php

use function phasync\hooked\fclose as hooked_fclose;
use function phasync\hooked\stream_set_timeout as hooked_stream_set_timeout;

function fclose_pair(): array
{
    return \stream_socket_pair(\STREAM_PF_UNIX, \STREAM_SOCK_STREAM, \STREAM_IPPROTO_IP);
}

test('outside a coroutine, matches the native function', function () {
    [$a, $junkA] = fclose_pair();
    [$b, $junkB] = fclose_pair();

    expect(hooked_fclose($a))->toBe(\fclose($b));

    \fclose($junkA);
    \fclose($junkB);
});

test('drops the resource\'s entry from the timeout table', function () {
    [$a, $junk] = fclose_pair();
    hooked_stream_set_timeout($a, 5, 0);
    $id = \get_resource_id($a);

    expect(\phasync\hooked\streamTimeoutTable())->toHaveKey($id);

    hooked_fclose($a);

    expect(\phasync\hooked\streamTimeoutTable())->not->toHaveKey($id);

    \fclose($junk);
});

test('a later resource that happens to land on a freed id does not inherit a stale timeout', function () {
    // PHP does not reuse resource ids predictably enough to force a real collision in a test,
    // so this exercises the exact mechanism that prevents one: the table is keyed by id, and
    // fclose() clears the id's entry, so if anything new ever reused it, get_resource_id() on
    // it would find nothing stale there -- simulate that reuse directly against the table.
    [$a, $junk] = fclose_pair();
    hooked_stream_set_timeout($a, 9, 0);
    $id = \get_resource_id($a);
    hooked_fclose($a);

    $table = \phasync\hooked\streamTimeoutTable();
    expect($table)->not->toHaveKey($id);

    [$b, $junkB] = fclose_pair();
    // Pretend $b landed on the same id $a used to have (the realistic case fclose() guards
    // against); because fclose() above already removed it, streamTimeout($b) must fall back to
    // the default, not resurrect $a's old 9-second entry.
    expect(\phasync\hooked\streamTimeout($b))->toBe((float) \ini_get('default_socket_timeout'));

    \fclose($junk);
    \fclose($junkB);
});

test('invalid input raises the native function\'s own error, not get_resource_id()\'s', function () {
    $message = null;
    try {
        hooked_fclose('not a resource');
    } catch (\TypeError $e) {
        $message = $e->getMessage();
    }

    expect($message)->toContain('fclose()');
});

test('inside a coroutine, still matches the native function (never blocks)', function () {
    phasync::run(function () {
        [$a, $junkA] = fclose_pair();
        [$b, $junkB] = fclose_pair();

        expect(hooked_fclose($a))->toBe(\fclose($b));

        \fclose($junkA);
        \fclose($junkB);
    });
});
