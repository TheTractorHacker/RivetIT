<?php

defined('FROM_POST_HANDLER') || die("Direct file access is not allowed");

if (isset($_GET['update']) || isset($_GET['update_db'])) {
    // Backup helpers (build_backup, backup_upload_to_s3, $BACKUP_DIR) live in the backup handler, which admin/post.php
    // only loads for the Backup page.
    require_once __DIR__ . '/backup.php';
}

// Full backup (database + uploads, same as Admin > Backup > Save to Server) taken before an update runs.
// Skipped only when the Update page's "Back up first" switch was turned off (no_backup=1). Returns an error
// message when the backup failed - the caller must then abort - or null when it is safe to go on.
// $reuseRecent: a backup made in the last 10 minutes counts (the DB update that follows an app update).
function update_pre_backup(bool $reuseRecent = false): ?string {
    global $mysqli, $BACKUP_DIR, $session_name;

    if (isset($_GET['no_backup'])) {
        return null;
    }

    if (!is_dir($BACKUP_DIR) && !@mkdir($BACKUP_DIR, 0750, true) && !is_dir($BACKUP_DIR)) {
        return 'Backup folder could not be created, so the update was not run. Check file permissions on the backups folder, or turn off "Back up first" to skip the backup.';
    }
    if (!is_writable($BACKUP_DIR)) {
        return 'Backup folder is not writable by the web server, so the update was not run. Fix the permissions on the backups folder, or turn off "Back up first" to skip the backup.';
    }

    if ($reuseRecent) {
        foreach (glob($BACKUP_DIR . '/itflow_*.zip') ?: [] as $existing) {
            // IT-RT14: a zip marked "<zip>.unrestorable" (the restore tools would refuse its dump) is not a safety net, whatever its age
            if (filemtime($existing) > time() - 600 && !is_file($existing . '.unrestorable')) {
                return null;
            }
        }
    }

    try {
        $result = build_backup($mysqli, 'manual', $BACKUP_DIR);
        if (empty($result['restorable'])) {
            // IT-RT13: the pre-update backup is the way back; one the restore tools would refuse is not a safety net (BackupStatus recorded the run as failed)
            logApp('Backup', 'error', 'Pre-update backup ' . $result['name'] . ' would be refused by the restore tools: ' . (string) ($result['restorable_reason'] ?? ''));
            return 'The backup was written, but its database dump would be refused when you restore it (' . htmlspecialchars(mb_substr((string) ($result['restorable_reason'] ?? ''), 0, 300), ENT_QUOTES | ENT_SUBSTITUTE) . '), so the update was not run. Fix that object and back up again, or turn off "Back up first" to update without a restorable backup.';
        }
        logAction('System', 'Backup Save', "$session_name saved backup {$result['name']} to server before an update");
        backup_upload_to_s3($result['path'], $result['name']);
    } catch (\Throwable $e) {
        logApp('Backup', 'error', 'Pre-update backup failed: ' . $e->getMessage());
        return 'The backup failed (' . htmlspecialchars(strtok($e->getMessage(), "\n"), ENT_QUOTES | ENT_SUBSTITUTE) . '), so the update was not run. Fix the problem, or turn off "Back up first" to update without a backup.';
    }

    return null;
}

// The empty lock file a stopped git left behind: removed only after releaseIndexLock() has checked it again.
if (isset($_GET['remove_git_lock'])) {

    validateCSRFToken($_GET['csrf_token'] ?? '');

    validateAdminRole(); // Old function

    require_once __DIR__ . '/../../includes/release_channel.php';
    if (releaseRemoveIndexLock(dirname(__DIR__, 2))) {
        logAction('App', 'Update', "$session_name removed a leftover git lock file");
        flash_alert('The leftover lock file was removed. Run the update again.');
    } else {
        flash_alert('Nothing was removed: there is no leftover lock file, an update is running, or something may still be using it.', 'warning');
    }
    redirect();

}

// Choose the release channel (Production or Beta). Refuses a channel this server cannot move to without going backwards.
if (isset($_POST['save_release_channel'])) {

    validateCSRFToken($_POST['csrf_token'] ?? '');

    validateAdminRole(); // Old function

    require_once __DIR__ . '/../../includes/release_channel.php';
    $new_channel = (string) ($_POST['release_channel'] ?? '');
    if (!isset(releaseChannels()[$new_channel])) {
        flash_alert('Choose Production or Beta.', 'error');
        redirect();
    }
    $old_channel = releaseChannelConfigured($mysqli, dirname(__DIR__, 2));
    if ($new_channel !== $old_channel) {
        ignore_user_abort(true);
        @set_time_limit(0);
        if (releaseGitRepoGuard(dirname(__DIR__, 2)) === null && ($fetch_problem = releaseFetch(dirname(__DIR__, 2))) !== null) {
            flash_alert(htmlspecialchars($fetch_problem, ENT_QUOTES | ENT_SUBSTITUTE), 'error');
            redirect();
        }
        $status = releaseChannelStatus(dirname(__DIR__, 2), $new_channel);
        if (!$status['ref_exists'] || !$status['can_switch']) {
            flash_alert(htmlspecialchars($status['reason'], ENT_QUOTES | ENT_SUBSTITUTE), 'error');
            redirect();
        }
    }
    // The setting is added by a database update; until it has run, say so instead of failing.
    $channel_column = mysqli_query($mysqli, "SHOW COLUMNS FROM settings LIKE 'config_release_channel'");
    if (!$channel_column || mysqli_num_rows($channel_column) === 0) {
        flash_alert('Run <strong>Update Database</strong> first: the release channel setting is added by that update.', 'error');
        redirect();
    }
    mysqli_query($mysqli, "UPDATE settings SET config_release_channel = '" . mysqli_real_escape_string($mysqli, $new_channel) . "' WHERE company_id = 1");
    logAction('App', 'Update', "$session_name set the release channel to $new_channel (was $old_channel)");
    flash_alert('Release channel set to <strong>' . htmlspecialchars(releaseChannels()[$new_channel]['label'], ENT_QUOTES | ENT_SUBSTITUTE) . '</strong>.' . ($new_channel !== $old_channel ? ' Run <strong>Update App</strong> to move this server onto it.' : ''));
    redirect();

}

if (isset($_GET['update'])) {

    validateCSRFToken($_GET['csrf_token'] ?? '');

    validateAdminRole(); // Old function

    // Stop with a plain explanation (not a half-run git command, a wasted backup or a used throttle slot) when the server cannot
    // update itself; the Checks panel on the Update page shows the same results.
    require_once __DIR__ . '/../../includes/update_checks.php';
    foreach (updateChecks(dirname(__DIR__, 2)) as $update_check) {
        if ($update_check['status'] === 'fail' && in_array($update_check['id'], ['exec', 'git', 'repo', 'gitwrite', 'treewrite', 'slow'], true)) {
            flash_alert('The update did not run: ' . htmlspecialchars($update_check['detail'] . ' ' . $update_check['fix'], ENT_QUOTES | ENT_SUBSTITUTE), 'error');
            redirect();
        }
    }

    // Throttle: this exec()s git fetch/pull and composer install, and (via update_pre_backup()) a full
    // DB dump + zip - repeated clicks (or a stolen admin session replaying the request) could tie up the
    // web server / disk I/O with no lock protecting this path (unlike update_db below, which takes a
    // Redis lock). Same abuse-guard throttle as Admin > Backup's manual build actions.
    require_once __DIR__ . '/../../includes/redis_guards.php';
    $update_throttle = rivetRateLimit('app_update:' . $session_user_id, 3, 60);
    if (!$update_throttle['allowed']) {
        header("HTTP/1.1 429 Too Many Requests");
        header("Retry-After: " . max(1, (int) $update_throttle['retry_after']));
        flash_alert('Update was just run. Please wait a minute and try again.', 'error');
        redirect();
    }

    require_once __DIR__ . '/../../includes/db_privileges.php';
    if (($db_problem = dbPrivilegeProblem($mysqli)) !== '') {
        flash_alert('<pre class="small mb-0" style="white-space:pre-wrap">' . htmlspecialchars($db_problem, ENT_QUOTES | ENT_SUBSTITUTE) . '</pre>', 'error');
        redirect();
    }

    if (($backup_error = update_pre_backup()) !== null) {
        flash_alert($backup_error, 'error');
        redirect();
    }

    // The whole update runs inside releaseApplyUpdate() (includes/release_channel.php): fetch, move onto the channel's branch,
    // fast-forward check BEFORE anything is touched, then restore the generated vendor files together and `git pull --ff-only`
    // (or reset --hard for the Advanced force update). `composer install` runs afterwards on EVERY exit path - success, refused,
    // or a git failure - because git does not carry all the PHP packages and an interrupted update must never leave
    // vendor/autoload.php naming a loader class that vendor/composer/autoload_real.php does not define (that took the site
    // down on 2026-10-06). Telemetry was removed: nothing is sent anywhere.
    require_once __DIR__ . '/../../includes/release_channel.php';
    require_once __DIR__ . '/../../includes/composer_install.php';
    $release_channel = releaseChannelConfigured($mysqli, dirname(__DIR__, 2));
    // A closed tab or a proxy that stops waiting must not end the request in the middle of the pull.
    ignore_user_abort(true);
    @set_time_limit(0);
    $update = releaseApplyUpdate(dirname(__DIR__, 2), $release_channel, isset($_GET['force_update']),
        function () { return rivetit_composer_install(dirname(__DIR__, 2)); });
    $composer_result = $update['post'];
    if (!$composer_result['ok']) {
        logApp('Update', 'error', 'composer install after update failed: ' . $composer_result['message']);
    }

    if (!$update['ok']) {
        logApp('Update', 'error', 'Update failed: ' . mb_substr($update['message'] . ($update['git_message'] !== '' ? "\n" . $update['git_message'] : ''), 0, 2000));
        if (str_contains($update['message'], 'index.lock')) {
            $advice = ' Git was stopped earlier, or is still working, and its lock file is in the way. Nothing was updated. Look at this page again in a few minutes: it then offers to remove the leftover file.';
        } elseif (stripos($update['message'], 'local changes') !== false || stripos($update['message'], 'would be overwritten') !== false) {
            $advice = ' Files were changed on this server by hand. Advanced: force update replaces them with the released ones.';
        } elseif (stripos($update['message'], 'permission denied') !== false) {
            $advice = ' The web server user cannot write to the install folder.';
        } else {
            $advice = '';
        }
        flash_alert('The update did not run: ' . htmlspecialchars(mb_substr($update['message'], 0, 400), ENT_QUOTES | ENT_SUBSTITUTE) . $advice, 'error');
        redirect();
    }

    logAction("App", "Update", "$session_name ran updates");

    $restored = $update['restored'] ?? [];
    $restored_note = '';
    if ($restored !== []) {
        logApp('Update', 'info', 'Restored to the released copy before updating: ' . mb_substr(implode(', ', $restored), 0, 900));
        $restored_note = ' ' . count($restored) . ' changed file(s) under vendor/ were put back to the released copy first: '
            . htmlspecialchars(implode(', ', array_slice($restored, 0, 5)), ENT_QUOTES | ENT_SUBSTITUTE) . (count($restored) > 5 ? ' and more (see the application log).' : '.');
    }

    if ($composer_result['ok']) {
        flash_alert('Update successful' . ($restored_note !== '' ? '.' . $restored_note : ''));
    } else {
        flash_alert('The code was updated, but the PHP packages could not be installed automatically ('
            . htmlspecialchars($composer_result['message'], ENT_QUOTES | ENT_SUBSTITUTE)
            . '). Run <code>composer install --no-dev</code> in the install folder (or use deploy/update.sh) before running Update Database.', 'warning');
    }

    sleep(1);

    redirect();

}

if (isset($_GET['update_db'])) {

    validateCSRFToken($_GET['csrf_token'] ?? '');

    //validateAdminRole(); // Old function

    // A slow server can outlast the web server's wait: finish the work anyway, never stop half way.
    ignore_user_abort(true);
    @set_time_limit(0);

    // Before the backup and any database step: the RivetCore on disk must be the one this code was built for.
    require_once __DIR__ . '/../../includes/composer_install.php';
    if (($core_problem = rivetit_core_version_problem(dirname(__DIR__, 2))) !== '') {
        flash_alert('The database was not updated. ' . htmlspecialchars($core_problem, ENT_QUOTES | ENT_SUBSTITUTE), 'error');
        redirect();
    }

    require_once __DIR__ . '/../../includes/db_privileges.php';
    if (($db_problem = updatePreflight($mysqli, dirname(__DIR__, 2), true)) !== '') {
        flash_alert('<pre class="small mb-0" style="white-space:pre-wrap">' . htmlspecialchars($db_problem, ENT_QUOTES | ENT_SUBSTITUTE) . '</pre>', 'error');
        redirect();
    }

    if (($backup_error = update_pre_backup(true)) !== null) {
        flash_alert($backup_error, 'error');
        redirect();
    }

    // One database update at a time: a second click or a CLI run while one is going must not run the same steps twice.
    require_once __DIR__ . '/../../includes/redis_guards.php';
    $update_lock = rivetLocks() ? rivetLocks()->acquire('update_db', 900) : null;
    if ($update_lock !== null && !$update_lock->held()) {
        flash_alert('A database update is already running. Wait for it to finish.', 'error');
        redirect();
    }

    // Get the current version
    require_once ('../includes/database_version.php');

    // Perform upgrades, if required. A step that throws has not advanced the version: show why, and it is safe to run again.
    try {
        require_once ('database_updates.php');
    } catch (\Throwable $e) {
        if ($update_lock !== null) {
            $update_lock->release();
        }
        logAction("Database", "Update", "$session_name: the database update stopped");
        error_log('Database update stopped: ' . $e->getMessage());
        flash_alert('The database update stopped: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE) . ' Fix the cause and run it again.', 'error');
        redirect();
    }

    // RivetCore's own migrations, whether or not this release has a numbered step for them (issue #95): only the pending ones run.
    require_once __DIR__ . '/../../includes/core_migrations.php';
    $core_migrations = rivetitRunCoreMigrations($mysqli);

    // The same mark the command-line update sets (scripts/update_cli.php): the restore tools then know this database as their own.
    require_once __DIR__ . '/../../deploy/lib/restore_guard.php';
    $version_row = mysqli_fetch_row(mysqli_query($mysqli, 'SELECT config_current_database_version FROM settings LIMIT 1'));
    rivetDatabaseAdoptAfterUpdate($mysqli, (string) ($installation_id ?? ''), $core_migrations['ok'], (string) ($version_row[0] ?? ''), LATEST_DATABASE_VERSION);

    if ($update_lock !== null) {
        $update_lock->release();
    }

    // Nothing to apply usually means the app itself was not updated (a failed Update App): do not call that a successful update.
    $nothing_to_do = $core_migrations['ok'] && $core_migrations['applied'] === [] && version_compare((string) CURRENT_DATABASE_VERSION, (string) LATEST_DATABASE_VERSION, '>=');

    if (!$nothing_to_do) {
        logAction("Database", "Update", "$session_name updated the database structure" . ($core_migrations['applied'] !== [] ? ' and ran RivetCore migrations ' . implode(', ', $core_migrations['applied']) : ''));
    }

    if (!$core_migrations['ok']) {
        flash_alert('The database structure was updated, but ' . htmlspecialchars($core_migrations['message'], ENT_QUOTES | ENT_SUBSTITUTE), 'warning');
    } elseif ($nothing_to_do) {
        require_once __DIR__ . '/../../includes/app_version.php';
        flash_alert('The database already matches the installed version ' . htmlspecialchars(APP_VERSION, ENT_QUOTES | ENT_SUBSTITUTE) . '. No database step was needed.', 'info');
    } else {
        flash_alert("Database structure update successful" . ($core_migrations['applied'] !== [] ? ' (' . count($core_migrations['applied']) . ' RivetCore migration' . (count($core_migrations['applied']) === 1 ? '' : 's') . ' applied)' : ''));
    }

    sleep(1);

    redirect();

}
