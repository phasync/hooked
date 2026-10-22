<?php

declare(strict_types=1);

test('a failed output write makes connection_aborted()/connection_status() true, and discards later output', function () {
    $out = run_sapi_scenario('connection_aborted');

    // A broken pipe on the real write is expected and realistic here (the whole point of this
    // scenario): native fwrite() itself emits this exact kind of notice for a genuinely dead
    // connection, so this is not an unexpected error -- just the one this test provokes on purpose.
    expect($out['stderr'])->toContain('Broken pipe');
    expect($out['result']['observed'])->toBe([
        \CONNECTION_NORMAL, \CONNECTION_NORMAL,
        \CONNECTION_ABORTED, \CONNECTION_ABORTED,
    ]);
});

test('outside a request, connection_aborted()/connection_status() are native', function () {
    expect(\phasync\hooked\connection_aborted())->toBe(\connection_aborted());
    expect(\phasync\hooked\connection_status())->toBe(\connection_status());
});
