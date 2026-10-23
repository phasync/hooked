<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| The bottom router must be invisible outside a request
|--------------------------------------------------------------------------
|
| Once sapi() has run at all, one real ob_start() level (the router) is installed forever (see
| sapi_internal.php's own docblocks). Outside a request, every one of phasync\hooked's ob_*
| introspection/end replacements must hide it completely: level counts, status/handler listings,
| and "no buffer" behaviour for the end/get/flush/clean family must all read as if it didn't
| exist. A level the application opens itself, outside a request, still works -- natively, above
| the hidden router.
|
| All of this needs a genuinely fresh process (run_sapi_scenario(), not an ordinary Pest test):
| tests/Pest.php installs the router eagerly, and PHPUnit/Pest's own real output buffering wraps
| every test in two further real levels of its own (confirmed empirically) -- both correctly
| *visible* (they are levels something else opened, same as the application's own would be), which
| would make an in-process "nothing but the router is here" assertion false for reasons that have
| nothing to do with this fix.
*/

test('ob_get_level() hides the router before and after the first sapi() call, in a fresh process', function () {
    $out = run_sapi_scenario('router_hidden_outside_request');

    expect($out['stderr'])->toBe('');
    $r = $out['result'];
    expect($r['before'])->toBe(0);
    expect($r['afterFirstSapiCall'])->toBe(0);
    expect($r['statusAfterInstall'])->toBe([]);
    expect($r['handlersAfterInstall'])->toBe([]);
    expect($r['iterations'])->toBe(0); // the while(ob_get_level()) loop never ran at all
});

test('ob_end_clean()/ob_end_flush()/ob_flush()/ob_clean()/ob_get_flush()/ob_get_clean() act as no buffer at all, with only the router behind them', function () {
    $out = run_sapi_scenario('router_hidden_outside_request');

    expect($out['stderr'])->toBe('');
    $r = $out['result'];
    expect($r['noBufferResults'])->toBe([
        'ob_flush' => false,
        'ob_clean' => false,
        'ob_end_flush' => false,
        'ob_end_clean' => false,
        'ob_get_flush' => false,
        'ob_get_clean' => false,
    ]);
    // Every one but ob_get_clean() warns (its own confirmed native quirk: silent on an empty
    // stack); the wording is native's "no buffer at all" one, not the gated-level one.
    expect($r['warnings'])->toHaveCount(5);
    foreach ($r['warnings'] as $warning) {
        expect($warning)->toContain('No buffer to');
    }
    expect($r['levelAfterNoBufferChecks'])->toBe(0); // the router is still there, unharmed
});

test('a level the application opens itself, outside a request, still works natively above the hidden router', function () {
    $out = run_sapi_scenario('router_hidden_outside_request');

    expect($out['stderr'])->toBe('');
    $r = $out['result'];
    expect($r['ownLevelWhileOpen'])->toBe(1); // not 2: the router is not counted
    expect($r['ownStatusWhileOpen'])->toHaveCount(1);
    expect($r['ownStatusWhileOpen'][0]['level'])->toBe(0);
    expect($r['ownHandlersWhileOpen'])->toBe(['default output handler']);
    expect($r['ownContent'])->toBe('own-level');
    expect($r['levelAfterOwnLevelClosed'])->toBe(0);
});

test('a request run after all of the above still works correctly', function () {
    $out = run_sapi_scenario('router_hidden_outside_request');

    expect($out['stderr'])->toBe('');
    $r = $out['result'];
    expect($r['worked'])->toBeTrue();
    expect($r['secondRequestOutput'])->toBe('still-works');
    expect($r['levelAtEnd'])->toBe(0);
});
