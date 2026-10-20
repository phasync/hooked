# phasync/hooked

PHP replacements for blocking global functions, so that code translated by
[phasync-babel](https://github.com/) (which rewrites calls to mapped global functions into calls
to these) waits cooperatively inside [phasync](https://github.com/phasync/phasync) coroutines,
without the phasync C extension.

Every replacement lives in namespace `phasync\hooked` and has the exact signature of the native
function it replaces. `src/map.php` returns the table phasync-babel reads to do the rewriting.

## Rules every replacement follows

1. Same signature as the native function (parameter names, types, defaults, by-reference
   parameters, return type).
2. **Outside a coroutine** (`\Fiber::getCurrent() === null`): call the native function and return
   its result. Nothing else.
3. **Inside a coroutine**, never block the process: wait with phasync (`phasync::readable()`,
   `phasync::writable()`, `phasync::sleep()`), then make one native call that cannot block. The
   result must equal what the native call would have returned: return value, warnings and errors
   (same message text), side effects (e.g. `stream_select()` modifying its array arguments).
4. Never leave a stream's blocking mode changed: if a replacement switches a stream to
   non-blocking for one call, it switches it back before returning, also on exceptions. A stream
   the caller already set to non-blocking themselves is left alone: the native call is used
   directly (it doesn't block).
5. Regular files (`stream_get_meta_data()['wrapper_type'] === 'plainfile'`) don't block: the
   native function is called directly, same as an in-memory stream (`php://memory`,
   `php://temp` -- not backed by a real file descriptor, so there is nothing for phasync's poller
   to wait on).
6. Data already in PHP's stream read buffer (`stream_get_meta_data()['unread_bytes'] > 0`) is
   readable now: no wait for the socket.
7. A stream's own timeout (`stream_set_timeout()`) is respected where that is possible -- see
   "Deviations" below for the one case where it is not.
8. No defensive guards, no catch-all fallbacks: misuse fails loudly, as the native function would.

## Functions implemented

### Time

`sleep`, `usleep`, `time_nanosleep`, `time_sleep_until`.

### Streams

`fread`, `fwrite`, `fputs`, `fgets`, `fgetc`, `fgetcsv`, `stream_get_contents`,
`stream_get_line`, `fpassthru`, `stream_copy_to_stream`; `stream_select`; `stream_socket_client`,
`fsockopen` (connect with `STREAM_CLIENT_ASYNC_CONNECT`, wait writable, then report the exact
result or error the blocking connect would); `stream_socket_accept`; `flock` (a blocking lock
request becomes repeated `LOCK_NB` attempts with a phasync backoff).

### Processes

`exec`, `shell_exec`, `system`, `passthru` (each runs `$command` cooperatively via its own
internal `proc_open()`, capturing only stdout -- stderr is inherited straight through, same as
the native functions); `popen`, `pclose`, `proc_open`, `proc_close`; `pcntl_wait`,
`pcntl_waitpid` (a blocking wait becomes repeated `WNOHANG` probes with a phasync backoff, the
same idea as `flock()`'s `LOCK_NB` backoff).

## Deviations from native behavior

Everything below is a real, confirmed gap between a hooked replacement and the native function it
replaces, kept because closing it would require something PHP does not expose, or would cost far
more implementation complexity than the case is worth. Nothing here is silent: each is also noted
in the relevant source file's docblock.

- **A stream's configured `stream_set_timeout()` cannot be read back.** Current PHP's
  `stream_get_meta_data()` no longer exposes the `sec`/`usec` keys it once did (confirmed
  empirically on PHP 8.5, and in php-src: PHP implements a socket stream's timeout with its own
  `poll()`/`select()` in userland, storing the value only in the stream's internal C struct --
  not even `ext-sockets`' `socket_get_option(SO_RCVTIMEO)` sees it, since the kernel socket
  option is never actually set). Every hooked stream read/write (`fread`, `fwrite`, `fputs`,
  `fgets`, `fgetc`, `fgetcsv`, `stream_get_contents`, `stream_get_line`, `fpassthru`,
  `stream_copy_to_stream`) therefore waits *unbounded* for the stream to become ready inside a
  coroutine, instead of giving up after a configured timeout the way the native blocking call
  would. Outside a coroutine, nothing changes: the native function (and its real timeout
  handling) runs directly.
- **A value split across more than one socket read may come back short.** `fgets`, `fgetc`,
  `fgetcsv` and `stream_get_line` each wait for readability once, then make one native call
  (rule 3). If the data they're after (a full line, a CSV record, `stream_get_line`'s `$ending`)
  has not entirely arrived by then, they return only what had arrived -- where the native blocking
  call would have kept reading until the real boundary. This is the direct, intended consequence
  of rule 3's "one native call": reimplementing each function's own parsing to loop until the
  real boundary is found would be a large, bug-prone reimplementation of standard library
  behavior for a case that only bites when a peer's write is itself slower than phasync's
  readiness wait resolves -- practical code avoids it by writing a complete line/record before a
  reader expects it. `fread`, `fwrite` and `fputs` share the same limitation when `$length` spans
  more than what a single read/write satisfies.
- **`stream_copy_to_stream()`'s seek-failure warning text.** When `$offset` is given and the
  source cannot seek, the native function emits two warnings: the engine's own (from whichever
  built-in is executing) and the function's own wrapping one. Calling `fseek()` from hooked
  userland code makes the engine's own warning name `fseek()` instead of `stream_copy_to_stream()`
  -- the one piece of warning text this cannot reproduce exactly, since it is generated by the
  engine for whichever built-in function is currently executing. The wrapping warning and the
  `false` return value still match exactly. (`stream_get_contents()`'s `$offset`, by contrast,
  checks `seekable` first and falls back to discarding bytes by reading, exactly like the native
  function does silently -- no warning either way, matching.)
- **`stream_select()`'s `$except` is never cooperatively waited on.** phasync has no wait
  primitive for an "exceptional condition" (out-of-band data); `$except` streams are only checked
  at the final zero-timeout native poll that reproduces the overall result. An exceptional
  condition that arises and clears entirely during the wait, without a watched `$read`/`$write`
  stream also becoming ready at the same moment, is missed. Separately, when `$read` and `$write`
  are both empty/null (nothing to race), the native function runs directly, which blocks the
  process for `$seconds` if given -- real translated I/O code never calls `stream_select()` this
  way (as a timer with no streams), so this is accepted rather than specially handled.
- **`stream_socket_client()`/`fsockopen()` depend on `ext-sockets` for exact failure
  reporting.** Reproducing the native blocking connect's precise `$error_code`/`$error_message`
  on a failed asynchronous connect (`STREAM_CLIENT_ASYNC_CONNECT`) uses
  `socket_import_stream()` + `socket_get_option(SOL_SOCKET, SO_ERROR)` -- confirmed to match the
  native blocking failure exactly (errno 111, "Connection refused" for a real refusal). `ext-sockets`
  is a common but optional PHP extension; without it loaded, these two hooked functions cannot
  determine a failed connect's cause inside a coroutine.
- **`popen()`/`pclose()` are reimplemented on `proc_open()`.** The native `popen()` handle gives
  no public way to poll whether its process has exited without reaping it (`pclose()` is the only
  such operation, and it is exactly the blocking call this package exists to replace), so hooked
  `popen()` starts the command with `proc_open()` instead, using `\STDIN`/`\STDOUT`/`\STDERR` as
  the descriptor spec entries for whichever two standard descriptors `$mode` does not capture
  (confirmed empirically to match native `popen()`'s own fd inheritance: a child's stderr under
  `popen($command, 'r')` reaches this process's own stderr, not the returned pipe), and records
  the association between the returned pipe and the process so `pclose()` can poll it
  cooperatively, the same way `proc_close()` does.
- **`exec()`/`shell_exec()`/`system()`/`passthru()` build their own child process.** None of the
  four hand the caller a stream to wait on, so each starts `$command` with its own internal
  `proc_open()` (a string command already runs through `/bin/sh -c`, same as the native
  functions), inheriting stdin/stderr the same way `popen()` does and capturing only stdout,
  which is read to EOF with the same chunked loop `stream_get_contents()`/`fpassthru()` use
  (`hookedReadLoop()`), then reaps the child the way `proc_close()` does. `exec()`'s `$output`
  and `system()`'s/`exec()`'s return value are built from the raw captured stdout with the exact
  algorithm the native functions use (confirmed empirically): split on `"\n"`, drop exactly one
  trailing empty segment if the capture ended in `"\n"`, `rtrim()` each remaining line, and take
  the last one. A `null === array_key_last($array)` check is used instead of
  `$array[array_key_last($array)] ?? ''` for the empty-output case, since the latter indexes with
  a `null` key, which PHP 8.5 deprecates ("Using null as array offset") where the native functions
  raise no such notice on empty output. All four return their documented failure value (`false`,
  or `null` for `shell_exec()`/`passthru()`) if the internal `proc_open()` call fails outright --
  essentially unreachable through a real shell command, the same caveat the native functions have
  (`sh -c anything` always "runs" even when `anything` itself fails).
