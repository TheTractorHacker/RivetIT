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
// No config.php: nothing is installed yet, so this is a new copy of the code on which composer has not run, not an update.
if (is_file(dirname(__DIR__) . '/config.php')) {
    $title = 'RivetIT is being updated';
    $lead = 'Try again in a few minutes.';
    $help = 'If this stays, an administrator can finish the update on the server, in the install folder, as the user that owns the files:';
    $command = 'php scripts/update_cli.php --update';
    $cli = "The update has not finished (PHP packages are incomplete). In the install folder, as the user that owns the files, run: $command";
} else {
    $title = 'RivetIT is not ready to be set up';
    $lead = 'The PHP packages are not installed yet.';
    $help = 'In the install folder run this, then reload this page:';
    $command = 'composer install --no-dev';
    $cli = "The PHP packages are not installed yet. In the install folder run: $command";
}
if (PHP_SAPI === 'cli') {
    fwrite(STDERR, $cli . "\n");
    exit(1);
}
if (!headers_sent()) {
    http_response_code(503);
    header('Cache-Control: no-store');
    header('Retry-After: 120');
    header('Content-Type: text/html; charset=UTF-8');
}
echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
    . '<title>' . $title . '</title></head><body><main><h1>' . $title . '</h1><p>' . $lead . '</p><p>' . $help . '</p><pre>' . $command . '</pre></main></body></html>';
exit;
