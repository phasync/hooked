# Task: phasync/hooked, tranches 1 and 2

Build `phasync/hooked` (namespace `phasync\hooked`, this directory, local git repo; never push or
publish): PHP replacements for blocking PHP functions, so that code translated by phasync-babel
(`~/dev/phasync-babel`, which rewrites calls to mapped global functions into calls to these) waits
cooperatively inside phasync coroutines, without the phasync extension.

Require `phasync/phasync` `^2.0.4` from Packagist. Read phasync's README and `phasync.php` first
(`vendor/phasync/phasync`): `phasync::sleep()`, `phasync::readable()`, `phasync::writable()`,
`phasync::run()`, `phasync::go()`, `phasync::await()`, `phasync\Util\ProcessRunner`.

## Rules for every replacement

1. Same signature as the native function (parameter names, types, defaults, by-reference
   parameters, return type). Function `phasync\hooked\fread` replaces `fread`, and so on.
2. **Outside a coroutine** (`\Fiber::getCurrent() === null`, or whatever phasync's own check is:
   look how `phasync::sleep()` decides), call the native function and return its result. Nothing
   else.
3. **Inside a coroutine**, never block the process: wait with phasync (`phasync::readable()`,
   `phasync::writable()`, `phasync::sleep()`), then make one native call that cannot block. The
   result must equal what the native call would have returned: return value, warnings and errors
   (same message text), side effects (e.g. `stream_select()` modifying its array arguments).
4. Never leave a stream's blocking mode changed: if you switch a stream to non-blocking for one
   call, switch it back before returning, also on exceptions. Streams the caller set to
   non-blocking themselves: call the native function directly (it doesn't block).
5. Regular files (`stream_get_meta_data()['wrapper_type'] === 'plainfile'`) don't block: call the
   native function directly.
6. Data already in PHP's stream read buffer (`stream_get_meta_data()['unread_bytes'] > 0`) is
   readable now: don't wait for the socket.
7. Respect the stream's own timeout (`stream_set_timeout()`): a read that times out natively must
   time out the same way (`timed_out` in the metadata, the same return value).
8. No defensive guards, no catch-all fallbacks: misuse fails loudly, as the native function would.

## Tranche 1: time and streams

`sleep`, `usleep`, `time_nanosleep`, `time_sleep_until`; `fread`, `fwrite`, `fputs`, `fgets`,
`fgetc`, `fgetcsv`, `stream_get_contents`, `stream_get_line`, `fpassthru`,
`stream_copy_to_stream`; `stream_select`; `stream_socket_client` and `fsockopen` (connect
asynchronously with `STREAM_CLIENT_ASYNC_CONNECT`, wait writable, then report the same result or
error the blocking connect would, honouring `$timeout`); `stream_socket_accept`; `flock`
(blocking lock requests become `LOCK_NB` attempts with a phasync backoff).

## Tranche 2: processes

`exec`, `shell_exec`, `system`, `passthru`, `popen`/`pclose`, `proc_open`/`proc_close`,
`pcntl_wait`/`pcntl_waitpid` (use `WNOHANG` with a phasync backoff). Output, exit codes and the
by-reference results (`exec`'s `$output`/`$result_code`) must match the native functions exactly.
Prefer phasync's `ProcessRunner` where it fits; read it first.

## Map for phasync-babel

`src/map.php` returns `['sleep' => 'phasync\hooked\sleep', ...]` for every function implemented.

## Tests (Pest, written first, one file per function)

For every function:
- a **differential test**: the same calls (normal cases, edge cases, error cases) run natively and
  through the replacement outside a coroutine; results, warnings and side effects identical;
- the same cases inside `phasync::run()` / a coroutine: results identical to native;
- an **interleaving test**: two coroutines, one blocked in the replacement (on a socket pair, a
  pipe, a sleeping child process, a held lock), the other making progress meanwhile, proven by an
  ordered log;
- blocking mode unchanged afterwards.

Run the suite without the phasync extension (it must not be loaded; check `extension_loaded`).
Run tests one file at a time while developing, the whole suite at the end. No benchmarks.

## Done when

All tests pass, `src/map.php` lists every implemented function, the README lists the functions,
the rules above, and anything that couldn't match native behaviour exactly (with the reason).
Commit as you go (messages end with
`Co-Authored-By: Claude Sonnet 5 <noreply@anthropic.com>`). Report: functions done, any that
deviate from native behaviour and why, test count.
