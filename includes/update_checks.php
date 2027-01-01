<?php

/*
 * Update page diagnostics (Administration > Update > Checks). Everything here is local: file permissions, git configuration and
 * refs that were already fetched. It never contacts the remote (the page's own fetch does that and reports its output).
 *
 * Each check is ['id', 'title', 'status' => ok|warn|fail|info, 'detail' => what was found, 'fix' => plain-English next step ('' when fine)].
 * The usual shared setup: the web server user (www-data) runs git against a checkout owned by the person who administers the server,
 * so a checkout the web user cannot write is updated from the command line instead.
 */

require_once __DIR__ . '/release_channel.php';
require_once __DIR__ . '/db_privileges.php';

/**
 * Run git in $dir with a time limit. Arguments are passed one per element and escaped here, never as a raw string.
 *
 * @param list<string> $args
 * @return array{0:int,1:list<string>}
 */
function updateCheckGit(string $dir, array $args): array
{
    $out = [];
    $code = 1;
    @exec('LC_ALL=C timeout ' . UPDATE_CHECK_GIT_SECONDS . ' ' . releaseGitCmd($dir) . ' -C ' . escapeshellarg($dir) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>&1', $out, $code);
    if ($code === 124) {
        throw new UpdateGitTooSlow(releaseTooSlow('answer', UPDATE_CHECK_GIT_SECONDS));
    }

    return [$code, $out];
}

/** A git check hit its time limit: nothing it would have told can be concluded. */
final class UpdateGitTooSlow extends \RuntimeException
{
}

function updateCheckWebUser(): string
{
    $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
    $name = $uid !== null && function_exists('posix_getpwuid') ? (posix_getpwuid($uid)['name'] ?? '') : (string) get_current_user();

    return $name !== '' ? $name : 'the web server user';
}

/** @return list<array{id:string,title:string,status:string,detail:string,fix:string}> */
function updateChecks(string $dir, ?string $currentDbVersion = null, ?string $latestDbVersion = null, ?\mysqli $db = null): array
{
    $checks = [];
    try {
        updateChecksRun($checks, $dir, $currentDbVersion, $latestDbVersion, $db);
    } catch (UpdateGitTooSlow $e) {
        $checks[] = ['id' => 'slow', 'title' => 'Git answers in time', 'status' => 'fail', 'detail' => $e->getMessage(), 'fix' => 'Wait until the server is less busy, then reload this page.'];
    }

    return $checks;
}

/** updateChecks() without the time-limit handling: adds to $checks as it goes. */
function updateChecksRun(array &$checks, string $dir, ?string $currentDbVersion, ?string $latestDbVersion, ?\mysqli $db): void
{
    $dir = rtrim($dir, '/');
    $user = updateCheckWebUser();
    $add = static function (string $id, string $title, string $status, string $detail, string $fix = '') use (&$checks): void {
        $checks[] = ['id' => $id, 'title' => $title, 'status' => $status, 'detail' => $detail, 'fix' => $fix];
    };

    // 1. PHP may run programs, and git exists
    $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));
    $execOff = in_array('exec', $disabled, true) || !function_exists('exec');
    if ($execOff) {
        $add('exec', 'PHP can run git', 'fail', 'The PHP function exec() is switched off, so the updater cannot run git at all.', 'Remove "exec" from disable_functions in the PHP configuration (php.ini or the php-hardening.ini file), then restart PHP-FPM.');

        return;
    }
    [$code, $out] = updateCheckGit($dir, ['--version']);
    if ($code !== 0) {
        $add('git', 'Git is installed', 'fail', 'Git did not run as ' . $user . '.', 'Install git (for example: apt install git) and make sure it is in the web server\'s PATH.');

        return;
    }
    $add('git', 'Git is installed', 'ok', trim((string) ($out[0] ?? 'git')) . ', run as ' . $user . '.');

    // 2. A git checkout the web user may use
    if (!is_dir($dir . '/.git') && !is_file($dir . '/.git')) {
        $add('repo', 'This folder is a git checkout', 'fail', 'There is no .git folder here, so there is nothing to update from.', (defined('APP_NAME') ? APP_NAME : 'This app') . ' updates itself from git. Install it with git clone, or update with the deploy script instead.');

        return;
    }
    [$code, $out] = updateCheckGit($dir, ['rev-parse', '--is-inside-work-tree']);
    $text = trim(implode(' ', $out));
    if ($code !== 0 && stripos($text, 'dubious ownership') !== false) {
        $add('repo', 'This folder is a git checkout', 'fail', 'Git refuses to work here because the folder is owned by a different user than ' . $user . '.',
            'The update checks name this folder as safe themselves, so this is not a safe.directory problem: ' . $dir . '/.git and ' . $dir . '/.git/config must be owned by ' . $user . ' and not writable by group or others. See "When an update refuses the .git folder" in docs/DEPLOYMENT.md.');
    } elseif ($code !== 0) {
        $add('repo', 'This folder is a git checkout', 'fail', 'Git could not read the repository: ' . substr($text, 0, 200), 'Check that ' . $user . ' can read the .git folder (ls -ld ' . $dir . '/.git).');
    } else {
        $add('repo', 'This folder is a git checkout', 'ok', 'Git can read the repository as ' . $user . '.');
    }

    // 3. .git writable by the web user (fetch writes FETCH_HEAD and objects; pull writes the index and refs)
    $git = $dir . '/.git';
    $unwritable = [];
    foreach (['', '/objects', '/refs', '/refs/heads', '/refs/remotes'] as $sub) {
        if (is_dir($git . $sub) && !is_writable($git . $sub)) {
            $unwritable[] = '.git' . $sub;
        }
    }
    foreach (['/index', '/HEAD', '/FETCH_HEAD'] as $file) {
        if (is_file($git . $file) && !is_writable($git . $file)) {
            $unwritable[] = '.git' . $file;
        }
    }
    if ($unwritable) {
        $owner = function_exists('posix_getpwuid') ? (posix_getpwuid((int) fileowner($git))['name'] ?? '?') : '?';
        $group = function_exists('posix_getgrgid') ? (posix_getgrgid((int) filegroup($git))['name'] ?? '?') : '?';
        $add('gitwrite', 'The web user can write to .git', 'fail', $user . ' cannot write to: ' . implode(', ', array_slice($unwritable, 0, 5)) . ' (owner ' . $owner . ', group ' . $group . '). Fetching and updating will fail.',
            'Update from the command line instead: see "When an update refuses the .git folder" in docs/DEPLOYMENT.md.');
    } else {
        $add('gitwrite', 'The web user can write to .git', 'ok', $user . ' can write to the repository.');
    }

    // 4. The app folder is writable (git pull replaces files; the database-version files are rewritten by every release)
    $locked = [];
    foreach (['', '/includes', '/admin', '/vendor/composer', '/includes/database_version.php', '/admin/database_updates.php'] as $p) {
        if (file_exists($dir . $p) && !is_writable($dir . $p)) {
            $locked[] = ltrim($p, '/') ?: '(app folder)';
        }
    }
    if ($locked) {
        $add('treewrite', 'The web user can write to the app files', 'fail', $user . ' cannot write to: ' . implode(', ', $locked) . '. Update App would stop partway.',
            'Update from the command line instead: see "When an update refuses the .git folder" in docs/DEPLOYMENT.md.');
    } else {
        $add('treewrite', 'The web user can write to the app files', 'ok', 'The app folder and the files a release replaces are writable.');
    }

    // 5. Remote configured (config only: no network call)
    $remote = RELEASE_REMOTE;
    [$code, $out] = updateCheckGit($dir, ['config', '--get', "remote.$remote.url"]);
    $url = $code === 0 ? trim((string) ($out[0] ?? '')) : '';
    if ($url === '') {
        $add('remote', 'The update source is set', 'fail', 'There is no git remote named "' . $remote . '", so there is nowhere to check for updates.', 'Add it: git -C ' . $dir . ' remote add ' . $remote . ' <repository url>');
    } else {
        $safeUrl = preg_replace('#//[^/@]+@#', '//***@', $url);
        $isSsh = (bool) preg_match('#^(ssh://|[A-Za-z0-9._-]+@[A-Za-z0-9._-]+:)#', $url);
        $detail = 'Remote "' . $remote . '" is ' . $safeUrl . ' (not contacted by this check).';
        $status = 'ok';
        $fix = '';
        if ($isSsh) {
            $home = getenv('HOME') ?: (function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['dir'] ?? '') : '');
            $keys = $home !== '' ? (glob($home . '/.ssh/id_*') ?: []) : [];
            $readable = array_filter($keys, static fn($f) => !str_ends_with($f, '.pub') && is_readable($f));
            $hasConfig = $home !== '' && is_readable($home . '/.ssh/config');
            if (!$readable && !$hasConfig && !getenv('GIT_SSH_COMMAND')) {
                $status = 'warn';
                $detail .= ' It uses SSH, but ' . $user . ' has no readable SSH key' . ($home !== '' ? ' in ' . $home . '/.ssh' : '') . '.';
                $fix = 'Create a read-only deploy key for ' . $user . ' (ssh-keygen under ' . ($home ?: 'its home folder') . '/.ssh), add its public key to the repository as a deploy key, or switch the remote to an https URL.';
            }
        }
        $add('remote', 'The update source is set', $status, $detail, $fix);

        // 6. Has a fetch worked before? (local refs only)
        $channel = releaseChannelFromBranch(releaseCurrentBranch($dir));
        $ref = $remote . '/' . releaseChannelBranch($channel);
        [$code] = updateCheckGit($dir, ['rev-parse', '--verify', '--quiet', $ref . '^{commit}']);
        $fetchHead = $git . '/FETCH_HEAD';
        $last = is_file($fetchHead) ? (int) filemtime($fetchHead) : 0;
        if ($code !== 0) {
            $add('fetched', 'Updates have been downloaded before', 'warn', 'The branch ' . $ref . ' has never been fetched on this server.', 'Open this page again after fixing any red item above; if it stays like this, check the remote address and that the server can reach it (firewall, DNS, SSH key).');
        } else {
            $add('fetched', 'Updates have been downloaded before', 'ok', $ref . ' is known' . ($last ? ', last fetch ' . date('Y-m-d H:i', $last) . '.' : '.'));
        }
    }

    // 7. Local changes that block a pull. Generated files (vendor/composer) are reset by Update App itself.
    [$code, $out] = updateCheckGit($dir, ['status', '--porcelain', '--untracked-files=no']);
    if ($code === 0) {
        $generated = [];
        $other = [];
        foreach ($out as $line) {
            $line = trim((string) $line);
            if ($line === '') {
                continue;
            }
            $path = trim(substr($line, 2));
            if (str_starts_with($path, 'vendor/') || str_starts_with($path, 'plugins/vendor/')) {
                $generated[] = $path;
            } else {
                $other[] = $path;
            }
        }
        if ($generated) {
            // Composer rewrites these on EVERY update (the post-update `composer install`), and Update App restores them before it pulls, so
            // they differ after every update by design. That is a note, not a warning: nothing needs fixing.
            $add('composer', 'Composer files are clean', 'info', count($generated) . ' generated file(s) under vendor/ differ from the release (for example ' . $generated[0] . '). Composer rewrites them after every update; this is normal.',
                'Nothing to do: Update App puts them back automatically before it pulls.');
        } else {
            $add('composer', 'Composer files are clean', 'ok', 'vendor/ matches the release.');
        }
        if ($other) {
            $add('dirty', 'No hand-edited files', 'warn', count($other) . (count($other) === 1 ? ' tracked file was' : ' tracked files were') . ' changed on this server (for example ' . $other[0] . '). A normal update may refuse to overwrite them.',
                'Keep the changes (commit or stash them), or use FORCE Update App, which discards them.');
        } else {
            $add('dirty', 'No hand-edited files', 'ok', 'No tracked file has been changed on this server.');
        }
    } else {
        $add('composer', 'Composer files are clean', 'warn', 'Could not read the working tree state: ' . substr(trim(implode(' ', $out)), 0, 160), 'Fix the repository problems above first.');
    }

    // 8. Database version against code version
    if ($currentDbVersion !== null && $latestDbVersion !== null) {
        $cmp = version_compare($latestDbVersion, $currentDbVersion);
        if ($cmp > 0) {
            $add('dbversion', 'Database matches the code', 'warn', 'The code expects database version ' . $latestDbVersion . ' but the database is at ' . $currentDbVersion . '.', 'Press Update Database at the top of this page (take a backup first).');
        } elseif ($cmp < 0) {
            $add('dbversion', 'Database matches the code', 'fail', 'The database (' . $currentDbVersion . ') is newer than this code (' . $latestDbVersion . '). The app may misbehave.', 'Do not run more updates. Bring the code forward to the release that matches the database, or restore a backup taken before the database was updated.');
        } else {
            $add('dbversion', 'Database matches the code', 'ok', 'Both are at ' . $currentDbVersion . '.');
        }
    }

    // The database account can create the views the schema needs
    if ($db !== null) {
        $problem = dbPrivilegeProblem($db);
        $engine = str_starts_with($problem, 'RivetIT needs MariaDB');
        $add('dbgrants', $engine ? 'The database server is MariaDB' : 'The database account can take updates', $problem === '' ? 'ok' : 'fail',
            $problem === '' ? 'It can create and read views.' : ($engine ? 'It is not MariaDB; updates do not run on it.' : 'It lacks a privilege that updates need.'), $problem);
    }

    // 9. Composer: informational. The release ships its vendor/ folder, so the server does not need it to update.
    $composer = trim((string) @shell_exec('command -v composer 2>/dev/null'));
    $entra_checks = [];
    if ($db !== null) {
        // 10. Entra / Intune connection (only when one is configured and enabled): client-secret expiry and stalled / failing syncs.
        try {
            $entra_checks = \ITFlow\Integrations\Microsoft\EntraHealth::checks($db);
        } catch (\Throwable) {
        }
    }
    if (!is_file($dir . '/vendor/autoload.php')) {
        $add('vendor', 'PHP libraries are present', 'fail', 'vendor/autoload.php is missing.', 'Run: composer install --no-dev (as the app owner) in ' . $dir . ', or restore vendor/ from the release.');
    } elseif ($composer === '') {
        $add('vendor', 'PHP libraries are present', 'info', 'The libraries are in place. Composer is not installed, which is fine: the release ships vendor/.');
    } else {
        $add('vendor', 'PHP libraries are present', 'ok', 'The libraries are in place and Composer is available (' . $composer . ').');
    }

    // 11. RivetCore migrations waiting (a release that moved the pinned RivetCore version): Update Database applies them.
    if ($db !== null) {
        require_once __DIR__ . '/core_migrations.php';
        $core_pending = rivetitCoreMigrationsPending($db);
        if ($core_pending !== null && $core_pending !== []) {
            $add('coremigrations', 'RivetCore migrations are applied', 'warn', count($core_pending) . ' RivetCore migration(s) have not been applied yet (' . implode(', ', array_slice($core_pending, 0, 5)) . (count($core_pending) > 5 ? ', ...' : '') . ').', 'Run Update Database on this page: it now applies them. Features that depend on them stay off or limited until it has run.');
        } elseif ($core_pending !== null) {
            $add('coremigrations', 'RivetCore migrations are applied', 'ok', 'Nothing is waiting.');
        } else {
            $add('coremigrations', 'RivetCore migrations are applied', 'warn', 'Could not check which RivetCore migrations have been applied.', 'Check the PHP error log, and that the PHP libraries are installed.');
        }
    }

    foreach ($entra_checks as $c) {
        $add($c['id'], $c['title'], $c['status'], $c['detail'], $c['fix']);
    }

    return;
}

/**
 * What an administrator runs (in a root shell) to install or refresh the root-owned tools and point the backup units at them. Nothing in it is
 * run from this web folder, and the commit id is the one the operator reads on the release page.
 */
function trustedToolingCommands(string $webUser, string $appDir, string $copy = '/usr/local/lib/rivetit/deploy'): string
{
    $app = escapeshellarg($appDir);
    // An older copy cannot fetch from a .git that belongs to the web user (standard git of Ubuntu 22.04 and 24.04): only a copy that can is told to refresh itself.
    if (is_file("$copy/update.sh") && str_contains((string) @file_get_contents("$copy/lib/common.sh"), '--upload-pack=runuser')) {
        return "$copy/update.sh --app-dir=$app --refresh-tooling --trust-commit=<commit id from the release page>\n"
            . "$copy/install-trusted-tooling.sh --repoint-units\nsystemctl daemon-reload";
    }

    return "d=$(mktemp -d /root/rivetit.XXXXXX) && git clone -q https://github.com/TheTractorHacker/RivetIT.git \"\$d\" && git -C \"\$d\" checkout -q <commit id from the release page>\n"
        . "bash \"\$d\"/deploy/install-trusted-tooling.sh --web-user=" . escapeshellarg($webUser) . " --app-dir=$app --repoint-units\nsystemctl daemon-reload\nrm -rf \"\${d:?}\"";
}

/**
 * HTML warning while the root-owned copy of deploy/ (deploy/install-trusted-tooling.sh) differs from the app's own: updating the app does not
 * refresh it, so the restore tool in it stays old. '' when there is no copy or it matches; a copy this user cannot read is one to check.
 */
function trustedToolingNotice(string $dir, string $copy = '/usr/local/lib/rivetit/deploy', bool $postgres = false): string
{
    // The RMM PostgreSQL scripts sit next to deploy/ in the root-owned folder; without them a PostgreSQL install makes no backup at all.
    $rmm = '';
    if ($postgres && (file_exists($copy) || file_exists(dirname($copy)))) {
        foreach (['rmm-postgres-backup.sh', 'rmm-postgres-restore.sh'] as $name) {
            $installed = dirname($copy) . "/rmm/$name";
            $shipped = "$dir/vendor/rivet/rivet-core/scripts/$name";
            if (!is_file($installed) || (is_file($shipped) && hash_file('sha256', $shipped) !== @hash_file('sha256', $installed))) {
                $command = 'sudo ' . $copy . '/install-trusted-tooling.sh --rmm-from-ref=<RivetCore commit of this release>';
                $rmm = '<div class="alert alert-danger">The PostgreSQL scripts in the root-owned tools are missing or older than the app. Until they are installed, the backup taken by update.sh before an update, a restore run as root, and backups run by root timers fail. Backups made by the app (Admin &gt; Backup and its schedule) are not affected. '
                    . 'Take the commit id from the RivetCore release page and run: <code>' . htmlspecialchars($command, ENT_QUOTES, 'UTF-8') . '</code></div>';
                break;
            }
        }
    }

    if (!file_exists($copy) && !file_exists(dirname($copy))) {
        return '';
    }
    $text = 'The restore tool on this server could not be compared with the app: check it. If it is older, take the commit id of this release from the release page on GitHub (not from this server) and run:';
    if (is_readable("$copy/lib/common.sh")) {
        $old = array_filter(glob("$dir/deploy/{*.sh,*.py,lib/*.sh,lib/*.php,lib/*.py}", GLOB_BRACE) ?: [],
            static fn (string $f): bool => @hash_file('sha256', $copy . substr($f, strlen("$dir/deploy"))) !== hash_file('sha256', $f));
        if (!$old) {
            return $rmm;
        }
        $text = 'The restore tool on this server is older than the app. Take the commit id of this release from the release page on GitHub (not from this server) and run:';
    } elseif (is_readable(dirname($copy)) && !file_exists($copy)) {
        return $rmm;
    }
    // With deploy/auto-refresh-tooling.sh on, the copy follows the app by itself: say so, and warn only when that does not work.
    $auto = trustedToolingAutoStatus(dirname($copy));
    if ($auto !== null) {
        $stale = time() - $auto['checked'] > 86400;
        if (!$stale && $auto['state'] === 'ahead') {
            return $rmm;   // the app was rolled back; the newer tools stay
        }
        if (!$stale && ($auto['state'] === 'ok' || time() - $auto['since'] < 86400)) {
            return $rmm . '<div class="alert alert-info">The restore tools on this server refresh by themselves, within about 15 minutes of an update.</div>';
        }
        $why = $stale ? 'The automatic refresh has not run for more than a day (systemctl status rivetit-tooling-refresh.timer).' : $auto['detail'];

        return $rmm . '<div class="alert alert-warning">The restore tools on this server are older than the app and their automatic refresh is failing: '
            . htmlspecialchars($why, ENT_QUOTES, 'UTF-8') . '</div>';
    }
    if (is_file("$copy/auto-refresh-tooling.sh")) {
        // the installed copy can do it: one command, once, and no commit ids again
        $enable = 'sudo ' . $copy . '/auto-refresh-tooling.sh --enable --app-dir=' . escapeshellarg($dir) . ' --channel=' . trustedToolingChannel($dir);

        return $rmm . '<div class="alert alert-warning">The restore tool on this server is older than the app. To have it refresh by itself from GitHub after every update, run once: <code>'
            . htmlspecialchars($enable, ENT_QUOTES, 'UTF-8') . '</code></div>';
    }
    if (!str_contains((string) @file_get_contents("$copy/lib/common.sh"), '--upload-pack=runuser')) {
        // an older copy cannot refresh itself from this app folder: a fresh download by root replaces it
        $owner = function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? 'www-data') : 'www-data';

        return $rmm . '<div class="alert alert-warning">' . $text . ' in a root shell (umask 022), then delete the downloaded folder: <pre class="mb-0">'
            . htmlspecialchars(trustedToolingCommands($owner, $dir, $copy), ENT_QUOTES, 'UTF-8') . '</pre></div>';
    }
    // Only the root-owned copy is run, and the operator brings the commit id: nothing this page could be changed to say is executed.
    $command = 'sudo ' . $copy . '/update.sh --app-dir=' . escapeshellarg($dir) . ' --refresh-tooling --trust-commit=<commit id from the release page>';

    return $rmm . '<div class="alert alert-warning">' . $text . ' <code>' . htmlspecialchars($command, ENT_QUOTES, 'UTF-8') . '</code></div>';
}

/**
 * What deploy/auto-refresh-tooling.sh last wrote, or null when it is off or never ran.
 *
 * @return array{state:string,since:int,checked:int,detail:string}|null
 */
function trustedToolingAutoStatus(string $toolDir): ?array
{
    $raw = is_readable("$toolDir/refresh.status") ? (string) file_get_contents("$toolDir/refresh.status", false, null, 0, 4000) : '';
    if (preg_match('/^state=(ok|ahead|failed|incomplete)\nsince=(\d+)\nchecked=(\d+)\ndetail=([^\n]*)$/m', $raw, $m) !== 1) {
        return null;
    }

    return ['state' => $m[1], 'since' => (int) $m[2], 'checked' => (int) $m[3], 'detail' => $m[4]];
}

/** The channel the checkout is on, read from .git/HEAD: only to fill in the command shown above. */
function trustedToolingChannel(string $dir): string
{
    return trim((string) @file_get_contents("$dir/.git/HEAD")) === 'ref: refs/heads/beta' ? 'beta' : 'production';
}

/** Whether the RMM data store is PostgreSQL; false when that cannot be read. */
function trustedToolingNeedsPostgres(?mysqli $mysqli): bool
{
    if ($mysqli === null || !function_exists('rivetRmmModule')) {
        return false;
    }
    try {
        return rivetRmmModule($mysqli)->settings()->dataStore() === \RivetCore\Rmm\Store\RmmDataStoreKind::POSTGRES;
    } catch (\Throwable $e) {
        return false;
    }
}
