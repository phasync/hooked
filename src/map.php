<?php

/**
 * The map phasync-babel (~/dev/phasync-babel) uses to rewrite calls to blocking global functions
 * into calls to their phasync\hooked replacements. Keys are the native function names; values are
 * the fully qualified replacement. Only functions actually implemented here are listed: a
 * function missing from this map is not rewritten.
 */

return [
    // Tranche 1: time
    'sleep' => 'phasync\hooked\sleep',
    'usleep' => 'phasync\hooked\usleep',
    'time_nanosleep' => 'phasync\hooked\time_nanosleep',
    'time_sleep_until' => 'phasync\hooked\time_sleep_until',

    // Tranche 1: streams
    'fread' => 'phasync\hooked\fread',
    'fwrite' => 'phasync\hooked\fwrite',
    'fputs' => 'phasync\hooked\fputs',
    'fgets' => 'phasync\hooked\fgets',
    'fgetc' => 'phasync\hooked\fgetc',
    'fgetcsv' => 'phasync\hooked\fgetcsv',
    'stream_get_contents' => 'phasync\hooked\stream_get_contents',
    'stream_get_line' => 'phasync\hooked\stream_get_line',
    'fpassthru' => 'phasync\hooked\fpassthru',
    'stream_copy_to_stream' => 'phasync\hooked\stream_copy_to_stream',
    'stream_select' => 'phasync\hooked\stream_select',
    'stream_socket_client' => 'phasync\hooked\stream_socket_client',
    'fsockopen' => 'phasync\hooked\fsockopen',
    'stream_socket_accept' => 'phasync\hooked\stream_socket_accept',
    'flock' => 'phasync\hooked\flock',
    'stream_set_timeout' => 'phasync\hooked\stream_set_timeout',
    'fclose' => 'phasync\hooked\fclose',

    // Tranche 2: processes
    'exec' => 'phasync\hooked\exec',
    'shell_exec' => 'phasync\hooked\shell_exec',
    'system' => 'phasync\hooked\system',
    'passthru' => 'phasync\hooked\passthru',
    'popen' => 'phasync\hooked\popen',
    'pclose' => 'phasync\hooked\pclose',
    'proc_open' => 'phasync\hooked\proc_open',
    'proc_close' => 'phasync\hooked\proc_close',
    'pcntl_wait' => 'phasync\hooked\pcntl_wait',
    'pcntl_waitpid' => 'phasync\hooked\pcntl_waitpid',

    // SAPI name (not a wait -- see src/php_sapi.php)
    'php_sapi_name' => 'phasync\hooked\php_sapi_name',
];
