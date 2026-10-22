<?php

return run_in_sapi(function () {
    \phasync\hooked\ob_start(static fn (string $b, int $p): string => \strtoupper($b));
    echo 'abc';

    return [\phasync\hooked\ob_get_contents(), \phasync\hooked\ob_get_length()];
});
