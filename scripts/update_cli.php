#!/usr/bin/env php
<?php

// Change to the directory of this script so that all shell commands run here
chdir(__DIR__);

// Ensure script is run only from the CLI
if (php_sapi_name() !== 'cli') {
    die("This script can only be run from the command line.\n");
}

// Ensure the script is run by the owner of the file
$fileOwner = fileowner(__FILE__);
$currentUser = posix_geteuid(); // Get the current effective user ID

if ($currentUser !== $fileOwner) {
    $ownerInfo = posix_getpwuid($fileOwner);
    $ownerName = $ownerInfo['name'] ?? 'unknown';
    fwrite(STDERR, "Error: This script must be run by the file owner ($ownerName) to proceed.\nYou could try sudo -u $ownerName php update_cli.php\n");
    exit(1);
}

// What git and composer write from here must not be group-writable: on Ubuntu `sudo -u www-data` gives umask 002.
umask(0022);

// IT-DS-twin-R12: this runs as the checkout's owner, possibly a more privileged user than the web user that can write .git/config and
// .git/hooks. Every git process started from here (and by composer) gets hooks, fsmonitor and the ext:: transport switched off through the
// environment, which outranks the repository's own config.
putenv('GIT_CONFIG_NOSYSTEM=1');
putenv('GIT_CONFIG_GLOBAL=/dev/null');
putenv('GIT_ATTR_NOSYSTEM=1');
putenv('GIT_TERMINAL_PROMPT=0');
putenv('GIT_CONFIG_COUNT=5');
putenv('GIT_CONFIG_KEY_0=core.hooksPath');         putenv('GIT_CONFIG_VALUE_0=/dev/null');
putenv('GIT_CONFIG_KEY_1=core.fsmonitor');         putenv('GIT_CONFIG_VALUE_1=false');
putenv('GIT_CONFIG_KEY_2=protocol.ext.allow');     putenv('GIT_CONFIG_VALUE_2=never');
putenv('GIT_CONFIG_KEY_3=core.sshCommand');        putenv('GIT_CONFIG_VALUE_3=ssh');
putenv('GIT_CONFIG_KEY_4=credential.helper');      putenv('GIT_CONFIG_VALUE_4=');
// (IT-DS-twin-RR2) The environment cannot list every key that runs code, so the repository itself must be protected: refuse to run git
// when .git or its config is not owned by this user or is group/other-writable, or the config names a command (releaseGitRepoGuard()).

require_once "../config.php";
// This script repairs an unfinished package step, so it has to start without a loadable vendor/.
define('RIVETIT_VENDOR_OPTIONAL', true);

// A function to print the help message so that we don't duplicate it
function printHelp() {
    echo "Usage: php update_cli.php [options]\n\n";
    echo "Options:\n";
    echo "  --help          Show this help message.\n";
    echo "  --update        Perform a git pull to update the application.\n";
    echo "  --force_update  Perform a git fetch and hard reset to the release channel's branch.\n";
    echo "  --update_db     Update the database structure to the latest version.\n";
    echo "  --preflight     Check that the database account can take updates, changing nothing.\n";
    echo "\nIf no options are provided, a standard update (git pull) is performed.\n";
}

// Define allowed options (removed 'user')
$allowed_options = [
    'help',
    'update',
    'force_update',
    'update_db',
    'preflight'
];

// Parse command-line options
$options = getopt('', ['update', 'force_update', 'update_db', 'preflight', 'help']);

// Check for invalid options by comparing argv against allowed options
$argv_copy = $argv;
array_shift($argv_copy); // Remove script name

foreach ($argv_copy as $arg) {
    if (substr($arg, 0, 2) === '--') {
        // Extract the option name (everything after -- and before = if present)
        $eqPos = strpos($arg, '=');
        if ($eqPos !== false) {
            $optName = substr($arg, 2, $eqPos - 2);
        } else {
            $optName = substr($arg, 2);
        }

        // Check if option name is allowed
        if (!in_array($optName, $allowed_options)) {
            echo "Error: Unrecognized option: $arg\n\n";
            printHelp();
            exit(1);
        }
    }
}

// If "help" is requested, show instructions and exit
if (isset($options['help'])) {
    printHelp();
    exit;
}

// If no recognized options are passed, default to --update
if (count($options) === 0) {
    $options['update'] = true;
}

// A server still on the frozen ppa:ondrej/php is told so (on stderr). Nothing is switched.
require_once __DIR__ . '/../includes/php_repo.php';
fwrite(STDERR, phpRepoFrozenPpaNotice());

// Checked before anything changes, and ahead of functions.php (which may load code an old PHP cannot). Before a pull the problem is just
// reported. Before database steps (the first update to this release runs this file only from here on: the old updater has already
// pulled) it also checks PHP and says how to go back.
require_once __DIR__ . '/../includes/db_privileges.php';
if (isset($options['preflight']) || isset($options['update']) || isset($options['force_update']) || isset($options['update_db'])) {
    $problem = isset($options['update_db']) ? updatePreflight($mysqli, dirname(__DIR__), true) : dbPrivilegeProblem($mysqli);
    if ($problem !== '') {
        fwrite(STDERR, $problem . "\n");
        exit(3);
    }
}

require_once "../functions.php";

// If "update" or "force_update" is requested
if (isset($options['update']) || isset($options['force_update'])) {
    // Same flow as the Update App button (includes/release_channel.php): fast-forward check first, `git pull --ff-only`,
    // generated vendor files restored together, and `composer install` on every exit path so the autoloader is never left
    // half updated.
    require_once __DIR__ . '/../includes/release_channel.php';
    require_once __DIR__ . '/../includes/composer_install.php';
    $release_channel = releaseChannelConfigured($mysqli ?? null, dirname(__DIR__));
    $update = releaseApplyUpdate(dirname(__DIR__), $release_channel, isset($options['force_update']),
        function () { return rivetit_composer_install(dirname(__DIR__)); });
    if ($update['switched']) {
        echo "Switched to the " . releaseChannelBranch($release_channel) . " branch.\n";
    }
    if ($update['git_message'] !== '') {
        echo $update['git_message'] . "\n";
    }
    if (!empty($update['restored'])) {
        echo "Put back to the released copy first: " . implode(', ', $update['restored']) . "\n";
    }
    if (!$update['post']['ok']) {
        fwrite(STDERR, "composer install failed: " . $update['post']['message'] . "\nRun composer install --no-dev in the install folder before using the site.\n");
    }
    if (!$update['ok']) {
        fwrite(STDERR, "Update stopped: " . $update['message'] . "\n");
        exit(1);
    }
    if (strpos($update['git_message'], 'Already up to date.') === false) {
        echo "Update successful\n";
    }
    if (!$update['post']['ok']) {
        exit(1);
    }
}

// If "update_db" is requested
if (isset($options['update_db'])) {
    // Before any database step: the RivetCore on disk must be the one this code was built for.
    require_once __DIR__ . '/../includes/composer_install.php';
    $core_problem = !defined('RIVETIT_VENDOR_LOADED')
        ? 'The PHP packages could not be loaded. Run "php scripts/update_cli.php --update", then run this again.'
        : rivetit_core_version_problem(dirname(__DIR__));
    if ($core_problem !== '') {
        fwrite(STDERR, "The database was not updated. " . $core_problem . "\n");
        exit(1);
    }

    require_once "../includes/database_version.php";

    $latest_db_version = LATEST_DATABASE_VERSION;

    // Fetch the current version from the database
    $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings LIMIT 1");
    $row = mysqli_fetch_assoc($result);
    DEFINE("CURRENT_DATABASE_VERSION", $row['config_current_database_version']);
    $old_db_version = $row['config_current_database_version'];

    // Now include the update logic. A step that throws (a failed RivetCore migration inside a numbered step, for example) has not advanced
    // the version, so say why and stop; running the update again is safe.
    try {
        require_once "../admin/database_updates.php";
    } catch (\Throwable $e) {
        fwrite(STDERR, "The database update stopped: " . $e->getMessage() . "\nFix the cause and run it again.\n");
        exit(1);
    }

    // RivetCore's own migrations (issue #95): only the pending ones run, with or without a numbered step in database_updates.php.
    require_once "../includes/core_migrations.php";
    $core_migrations = rivetitRunCoreMigrations($mysqli);
    if ($core_migrations['applied'] !== []) {
        echo "RivetCore migrations applied: " . implode(', ', $core_migrations['applied']) . ".\n";
    }
    if (!$core_migrations['ok']) {
        fwrite(STDERR, $core_migrations['message'] . "\n");
        $core_migrations_failed = true;
    }

    // After database_updates.php has done its job, fetch the updated current DB version again
    $result = mysqli_query($mysqli, "SELECT config_current_database_version FROM settings LIMIT 1");
    $row = mysqli_fetch_assoc($result);
    $new_db_version = $row['config_current_database_version'];

    // An installation set up before databases were marked as its own gets the mark now, so a restore over it asks nothing. Only after an
    // update that really finished.
    require_once __DIR__ . '/../deploy/lib/restore_guard.php';
    rivetDatabaseAdoptAfterUpdate($mysqli, (string) ($installation_id ?? ''), $core_migrations['ok'], (string) $new_db_version, $latest_db_version);

    if ($old_db_version !== $latest_db_version) {
        echo "Database updated from version $old_db_version to $new_db_version.\n";
        echo "The latest database version is $latest_db_version.\n";
    } elseif ($core_migrations['applied'] !== []) {
        echo "Database version was already $latest_db_version; the pending RivetCore migrations were applied.\n";
    } elseif ($core_migrations['ok']) {
        echo "Database is already at the latest version ($latest_db_version). No updates were applied.\n";
    }
}

// A failed Core migration must not look like a successful update to whatever ran this (cron, a deploy script).
if (!empty($core_migrations_failed)) {
    fwrite(STDERR, "The database update did not finish: a RivetCore migration failed.\n");
    exit(1);
}
