<?php
/*
 * The one place the common bootstrap loads vendor/autoload.php. An update that was stopped while composer was replacing a package leaves a
 * loader that cannot load; without this every page, sign-in included, answered 500 and so did the command-line updater. Nobody can be
 * signed in at this point, so the page has no button and says nothing about the server.
 */
require_once __DIR__ . '/composer_install.php';

if (rivetit_autoload_problem(dirname(__DIR__)) === '') {
    try {
        require_once dirname(__DIR__) . '/vendor/autoload.php';
        define('RIVETIT_VENDOR_LOADED', true);

        return;
    } catch (\Throwable $e) {
        error_log('vendor/autoload.php could not be loaded: ' . $e->getMessage());
    }
}
// scripts/update_cli.php is the way out of this state and needs nothing from vendor/.
if (defined('RIVETIT_VENDOR_OPTIONAL')) {
    return;
}
$finish = 'php scripts/update_cli.php --update';
if (PHP_SAPI === 'cli') {
    fwrite(STDERR, "The update has not finished (PHP packages are incomplete). In the install folder, as the user that owns the files, run: $finish\n");
    exit(1);
}
if (!headers_sent()) {
    http_response_code(503);
    header('Cache-Control: no-store');
    header('Retry-After: 120');
    header('Content-Type: text/html; charset=UTF-8');
}
echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
    . '<title>RivetIT is being updated</title></head><body><main><h1>RivetIT is being updated</h1><p>Try again in a few minutes.</p>'
    . '<p>If this stays, an administrator can finish the update on the server, in the install folder, as the user that owns the files:</p>'
    . '<pre>' . $finish . '</pre></main></body></html>';
exit;
