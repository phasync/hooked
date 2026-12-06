# Changelog

## Unreleased

- The README's program runs in CI and must print what the README shows (`tests/DocsTest.php`, whose header has the conventions).
- README: says up front when hooked is needed (only without ext-phasync); drops references to a Swerve `--ext` option and a `swerve-modes` package that do not exist.
- Sessions: `$_SESSION` is left to the request's scope, which already keeps it per request; strict mode refuses an unknown id given to `session_id()`, as ext/session does.
- PHP 8.3 is the floor (composer.json said `>=8.1`); CI runs PHP 8.3 to 8.6, and the tests pass on 8.6 without warnings (session strict mode is on by default there).
- README: a first working example at the top; an Install section; who keeps `$_SESSION` per request; `sapi()`'s reference is in ext-swerve.
- Tests: processes a test starts end with the test run; CI fails when a test leaves a process.

## v0.1.0

First release.
