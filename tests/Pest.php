<?php

/*
|--------------------------------------------------------------------------
| Precondition: the phasync extension must not be loaded
|--------------------------------------------------------------------------
|
| phasync\hooked exists to make phasync's cooperative waiting work *without*
| the phasync extension (ext-phasync already overrides blocking functions
| itself, making this package redundant there). The whole suite is only
| meaningful without it, so fail loudly and immediately if it is present.
*/

if (\extension_loaded('phasync')) {
    throw new \RuntimeException('The phasync extension is loaded; phasync\hooked tests must run without it.');
}
