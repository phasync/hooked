<?php

declare(strict_types=1);

test('two requests running concurrently in coroutines never mix output, headers or buffers', function () {
    $out = run_sapi_scenario('interleaving');

    expect($out['stderr'])->toBe('');
    $result = $out['result'];

    // Genuinely interleaved (A started sleeping first, but B's shorter first sleep wakes B before
    // A's, and A's longer second sleep lets B finish first overall) -- proof the two coroutines
    // actually ran concurrently, not one after the other.
    expect($result['log'])->toBe(['A-before-sleep-1', 'B-before-sleep-1', 'B-after-sleep-1', 'A-after-sleep-1']);

    expect($result['outputA'])->toBe('A-1 A-2 A-3');
    expect($result['outputB'])->toBe('B-1 B-2 B-3');
    expect($result['headersA'])->toBe([[200, null, ['X-Request: A', 'Content-type: text/html; charset=UTF-8']]]);
    expect($result['headersB'])->toBe([[200, null, ['X-Request: B', 'Content-type: text/html; charset=UTF-8']]]);
});
