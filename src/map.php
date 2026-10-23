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

    // sapi(): output buffering (see src/sapi.php, src/ob_functions.php)
    'ob_start' => 'phasync\hooked\ob_start',
    'ob_get_contents' => 'phasync\hooked\ob_get_contents',
    'ob_get_clean' => 'phasync\hooked\ob_get_clean',
    'ob_get_flush' => 'phasync\hooked\ob_get_flush',
    'ob_end_clean' => 'phasync\hooked\ob_end_clean',
    'ob_end_flush' => 'phasync\hooked\ob_end_flush',
    'ob_flush' => 'phasync\hooked\ob_flush',
    'ob_clean' => 'phasync\hooked\ob_clean',
    'ob_get_level' => 'phasync\hooked\ob_get_level',
    'ob_get_length' => 'phasync\hooked\ob_get_length',
    'ob_get_status' => 'phasync\hooked\ob_get_status',
    'ob_list_handlers' => 'phasync\hooked\ob_list_handlers',
    'ob_implicit_flush' => 'phasync\hooked\ob_implicit_flush',
    'flush' => 'phasync\hooked\flush',

    // sapi(): headers (see src/header_functions.php)
    'header' => 'phasync\hooked\header',
    'header_remove' => 'phasync\hooked\header_remove',
    'headers_list' => 'phasync\hooked\headers_list',
    'headers_sent' => 'phasync\hooked\headers_sent',
    'http_response_code' => 'phasync\hooked\http_response_code',
    'setcookie' => 'phasync\hooked\setcookie',
    'setrawcookie' => 'phasync\hooked\setrawcookie',
    'header_register_callback' => 'phasync\hooked\header_register_callback',

    // sapi(): the connection (see src/connection_functions.php)
    'connection_aborted' => 'phasync\hooked\connection_aborted',
    'connection_status' => 'phasync\hooked\connection_status',

    // sapi(): the request body (see src/fopen.php, src/file_get_contents.php, src/readfile.php,
    // src/request_parse_body.php)
    'fopen' => 'phasync\hooked\fopen',
    'file_get_contents' => 'phasync\hooked\file_get_contents',
    'readfile' => 'phasync\hooked\readfile',
    'request_parse_body' => 'phasync\hooked\request_parse_body',
    'is_uploaded_file' => 'phasync\hooked\is_uploaded_file',
    'move_uploaded_file' => 'phasync\hooked\move_uploaded_file',

    // sapi(): the session (see src/session_functions.php, src/session_internal.php,
    // src/session_serialize.php)
    'session_start' => 'phasync\hooked\session_start',
    'session_id' => 'phasync\hooked\session_id',
    'session_name' => 'phasync\hooked\session_name',
    'session_status' => 'phasync\hooked\session_status',
    'session_write_close' => 'phasync\hooked\session_write_close',
    'session_commit' => 'phasync\hooked\session_commit',
    'session_abort' => 'phasync\hooked\session_abort',
    'session_reset' => 'phasync\hooked\session_reset',
    'session_destroy' => 'phasync\hooked\session_destroy',
    'session_unset' => 'phasync\hooked\session_unset',
    'session_regenerate_id' => 'phasync\hooked\session_regenerate_id',
    'session_create_id' => 'phasync\hooked\session_create_id',
    'session_encode' => 'phasync\hooked\session_encode',
    'session_decode' => 'phasync\hooked\session_decode',
    'session_get_cookie_params' => 'phasync\hooked\session_get_cookie_params',
    'session_set_cookie_params' => 'phasync\hooked\session_set_cookie_params',
    'session_save_path' => 'phasync\hooked\session_save_path',
    'session_module_name' => 'phasync\hooked\session_module_name',
    'session_cache_limiter' => 'phasync\hooked\session_cache_limiter',
    'session_cache_expire' => 'phasync\hooked\session_cache_expire',
    'session_set_save_handler' => 'phasync\hooked\session_set_save_handler',
    'session_gc' => 'phasync\hooked\session_gc',
    'session_register_shutdown' => 'phasync\hooked\session_register_shutdown',
];
