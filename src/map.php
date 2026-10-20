<?php

/**
 * The map phasync-babel (~/dev/phasync-babel) uses to rewrite calls to blocking global functions
 * into calls to their phasync\hooked replacements. Keys are the native function names; values are
 * the fully qualified replacement. Only functions actually implemented here are listed: a
 * function missing from this map is not rewritten.
 */

return [
    'sleep' => 'phasync\hooked\sleep',
    'usleep' => 'phasync\hooked\usleep',
    'time_nanosleep' => 'phasync\hooked\time_nanosleep',
    'time_sleep_until' => 'phasync\hooked\time_sleep_until',
    'flock' => 'phasync\hooked\flock',
];
