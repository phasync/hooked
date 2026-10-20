<?php

/**
 * Composer's "files" autoload entry point: requires every function file in this directory.
 *
 * Plain functions, unlike classes, cannot be autoloaded on demand -- there is nothing for
 * Composer's autoloader to intercept -- so they are all loaded eagerly here instead, the same
 * way phasync's own `src/functions.php` is wired up in its composer.json. New `src/*.php` files
 * are picked up automatically; `map.php` is excluded because it is data (an array phasync-babel
 * reads), not a file of function declarations to execute standalone.
 */

foreach (\glob(__DIR__ . '/*.php') as $file) {
    if (__FILE__ === $file || __DIR__ . '/map.php' === $file) {
        continue;
    }
    require_once $file;
}
