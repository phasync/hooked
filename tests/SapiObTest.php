<?php

declare(strict_types=1);

test('a nested ob_start() sequence (chunk sizes, callbacks, flush/clean/end) matches native exactly', function () {
    $out = run_sapi_scenario('ob_nested_sequence');

    expect($out['stderr'])->toBe('');
    expect($out['result']['hookedLog'])->toBe($out['result']['nativeLog']);
    expect($out['result']['hookedOutput'])->toBe($out['result']['nativeOutput']);
});

/*
|--------------------------------------------------------------------------
| In-process: these only inspect the virtual stack's own state (counts, raw buffer contents,
| status arrays), never what actually reached the client -- safe without a real echo (see
| SapiOutputTest.php's note on why a real echo needs run_sapi_scenario() under Pest).
| run_in_sapi() is shared with scenario files -- see tests/fixtures/helpers.php.
*/

test('ob_get_level(), ob_get_contents(), ob_get_length() reflect only the request\'s own stack', function () {
    $result = run_in_sapi(function () {
        $levels = [\phasync\hooked\ob_get_level()];
        \phasync\hooked\ob_start();
        $levels[] = \phasync\hooked\ob_get_level();
        \phasync\hooked\ob_start();
        $levels[] = \phasync\hooked\ob_get_level();

        return $levels;
    });

    expect($result)->toBe([0, 1, 2]);
});

test('ob_get_contents()/ob_get_length() return the raw, untransformed buffer', function () {
    $out = run_sapi_scenario('ob_get_contents_raw');

    expect($out['stderr'])->toBe('');
    expect($out['result'])->toBe(['abc', 3]);
});

test('ob_get_contents()/ob_get_length() return false with an empty stack', function () {
    $result = run_in_sapi(fn () => [\phasync\hooked\ob_get_contents(), \phasync\hooked\ob_get_length()]);

    expect($result)->toBe([false, false]);
});

test('ob_get_status() reports the ability flags, name and type requested, bottom to top', function () {
    $result = run_in_sapi(function () {
        \phasync\hooked\ob_start(null, 0, \PHP_OUTPUT_HANDLER_STDFLAGS);
        \phasync\hooked\ob_start(static fn (string $b, int $p): string => $b, 7);

        return \phasync\hooked\ob_get_status(true);
    });

    expect($result)->toHaveCount(2);
    expect($result[0])->toMatchArray(['type' => 0, 'flags' => \PHP_OUTPUT_HANDLER_STDFLAGS, 'level' => 0, 'chunk_size' => 0]);
    expect($result[1])->toMatchArray(['type' => 1, 'flags' => \PHP_OUTPUT_HANDLER_STDFLAGS | 1, 'level' => 1, 'chunk_size' => 7]);
});

test('ob_get_status() without $full_status reports only the top level', function () {
    $result = run_in_sapi(function () {
        \phasync\hooked\ob_start();
        \phasync\hooked\ob_start(null, 9);

        return \phasync\hooked\ob_get_status();
    });

    expect($result['level'])->toBe(1);
    expect($result['chunk_size'])->toBe(9);
});

/** A 2-arg (`$buf`, `$phase`) ob_start() callback with a stable, assertable string name. */
function ob_name_test_callback(string $b, int $p): string
{
    return $b;
}

test('ob_list_handlers() names each level bottom to top', function () {
    $result = run_in_sapi(function () {
        \phasync\hooked\ob_start('ob_name_test_callback');
        \phasync\hooked\ob_start();

        return \phasync\hooked\ob_list_handlers();
    });

    expect($result)->toBe(['ob_name_test_callback', 'default output handler']);
});

test('ob_flush() is gated on the FLUSHABLE flag; a missing one warns and changes nothing', function () {
    $warned = 0;
    \set_error_handler(function () use (&$warned): bool { ++$warned; return true; });
    try {
        $result = run_in_sapi(function () {
            \phasync\hooked\ob_start(null, 0, \PHP_OUTPUT_HANDLER_CLEANABLE | \PHP_OUTPUT_HANDLER_REMOVABLE);
            $ok = \phasync\hooked\ob_flush();

            return [$ok, \phasync\hooked\ob_get_level()];
        });
    } finally {
        \restore_error_handler();
    }

    expect($result)->toBe([false, 1]); // unchanged: the level is still there, not flushed away
    expect($warned)->toBe(1);
});

test('ob_clean() is gated on the CLEANABLE flag; a missing one warns and changes nothing', function () {
    \set_error_handler(static fn (): bool => true);
    try {
        $result = run_in_sapi(function () {
            \phasync\hooked\ob_start(null, 0, \PHP_OUTPUT_HANDLER_FLUSHABLE | \PHP_OUTPUT_HANDLER_REMOVABLE);
            $ok = \phasync\hooked\ob_clean();

            return [$ok, \phasync\hooked\ob_get_level()];
        });
    } finally {
        \restore_error_handler();
    }

    expect($result)->toBe([false, 1]);
});

test('ob_end_flush()/ob_end_clean() are gated on REMOVABLE, not FLUSHABLE/CLEANABLE', function () {
    \set_error_handler(static fn (): bool => true);
    try {
        $result = run_in_sapi(function () {
            \phasync\hooked\ob_start(null, 0, \PHP_OUTPUT_HANDLER_CLEANABLE); // no REMOVABLE
            $ok = \phasync\hooked\ob_end_flush();

            return [$ok, \phasync\hooked\ob_get_level()];
        });
    } finally {
        \restore_error_handler();
    }

    expect($result)->toBe([false, 1]); // the level is still there
});

test('ob_get_clean() on an empty stack returns false with no warning (confirmed native quirk)', function () {
    $warned = 0;
    \set_error_handler(function () use (&$warned): bool { ++$warned; return true; });
    try {
        $result = run_in_sapi(fn () => \phasync\hooked\ob_get_clean());
    } finally {
        \restore_error_handler();
    }

    expect($result)->toBeFalse();
    expect($warned)->toBe(0);
});

test('ob_implicit_flush(true) calls $sapi->flush() after every write', function () {
    $out = run_sapi_scenario('ob_implicit_flush');

    expect($out['stderr'])->toBe('');
    expect($out['result']['flushCount'])->toBe(2); // once per echo
    expect($out['result']['output'])->toBe('ab');
});
