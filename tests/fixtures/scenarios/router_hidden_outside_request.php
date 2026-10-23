<?php

/**
 * A fresh process: before anything else, no sapi() has ever run, so the router isn't installed
 * yet -- ob_get_level() outside a request must be 0 either way. After one sapi() call installs
 * it, every introspection/end/get/flush/clean replacement must still read as if there were no
 * buffer at all: boot-time cleanup code that doesn't know about it
 * (`while (ob_get_level()) ob_end_clean();`) must not touch it at all, and a request run
 * afterwards must still work.
 */

$before = \phasync\hooked\ob_get_level();

$sapi = new SapiDouble();
phasync::run(function () use ($sapi) {
    \phasync\hooked\sapi(function () {
        // no-op: just installs the router
    }, $sapi);
});

$afterFirstSapiCall = \phasync\hooked\ob_get_level();
$statusAfterInstall = \phasync\hooked\ob_get_status(true);
$handlersAfterInstall = \phasync\hooked\ob_list_handlers();

$iterations = 0;
while (\phasync\hooked\ob_get_level()) {
    \phasync\hooked\ob_end_clean();
    ++$iterations;
    if ($iterations > 10) {
        break; // a safety net for this test script, never reached if the fix works
    }
}

// Every end/get/flush/clean function, with nothing but the (hidden) router behind it, must act
// exactly like "no buffer at all": false, and native's own "No buffer to ..." wording -- not the
// gated-level one -- except ob_get_clean()'s own confirmed silent quirk.
$warnings = [];
\set_error_handler(function (int $errno, string $message) use (&$warnings): bool {
    $warnings[] = $message;

    return true;
});
$noBufferResults = [
    'ob_flush' => \phasync\hooked\ob_flush(),
    'ob_clean' => \phasync\hooked\ob_clean(),
    'ob_end_flush' => \phasync\hooked\ob_end_flush(),
    'ob_end_clean' => \phasync\hooked\ob_end_clean(),
    'ob_get_flush' => \phasync\hooked\ob_get_flush(),
    'ob_get_clean' => \phasync\hooked\ob_get_clean(), // no warning for this one (confirmed native quirk)
];
\restore_error_handler();
$levelAfterNoBufferChecks = \phasync\hooked\ob_get_level();

// A level the code opens itself, outside a request, still works natively above the router.
\ob_start();
echo 'own-level';
$ownLevelWhileOpen = \phasync\hooked\ob_get_level();
$ownStatusWhileOpen = \phasync\hooked\ob_get_status(true);
$ownHandlersWhileOpen = \phasync\hooked\ob_list_handlers();
$ownContent = \ob_get_clean();
$levelAfterOwnLevelClosed = \phasync\hooked\ob_get_level();

// A later request still works.
$sapi2 = new SapiDouble();
$worked = null;
phasync::run(function () use ($sapi2, &$worked) {
    \phasync\hooked\sapi(function () use (&$worked) {
        echo 'still-works';
        $worked = true;
    }, $sapi2);
});

return [
    'before' => $before,
    'afterFirstSapiCall' => $afterFirstSapiCall,
    'statusAfterInstall' => $statusAfterInstall,
    'handlersAfterInstall' => $handlersAfterInstall,
    'iterations' => $iterations,
    'noBufferResults' => $noBufferResults,
    'warnings' => $warnings,
    'levelAfterNoBufferChecks' => $levelAfterNoBufferChecks,
    'ownLevelWhileOpen' => $ownLevelWhileOpen,
    'ownStatusWhileOpen' => $ownStatusWhileOpen,
    'ownHandlersWhileOpen' => $ownHandlersWhileOpen,
    'ownContent' => $ownContent,
    'levelAfterOwnLevelClosed' => $levelAfterOwnLevelClosed,
    'worked' => $worked,
    'secondRequestOutput' => $sapi2->drain(),
    'levelAtEnd' => \phasync\hooked\ob_get_level(),
];
