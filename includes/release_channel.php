<?php

/*
 * Release channel: which line of releases this server follows.
 *
 *   production  the tested, stable line.
 *   beta        early access: newer, changes more often, may carry unfinished work.
 *
 * Each channel is a branch of the project's git repository. The channel is a setting (Administration > Update), the update check and
 * the Update App button follow it, and a server only ever moves FORWARD along a branch: switching to a channel whose latest release is
 * older than the code already running is refused, because the database may already be newer than that code can read.
 */

// How long the update waits for git. A check only reads the local repository; a fetch may be large on a small server, and has to
// answer before the web server gives up on the page (300 seconds). The step that changes files has no limit.
if (!defined('UPDATE_CHECK_GIT_SECONDS')) {
    define('UPDATE_CHECK_GIT_SECONDS', 30);
}
if (!defined('UPDATE_FETCH_SECONDS')) {
    define('UPDATE_FETCH_SECONDS', 270);
}
if (!defined('RELEASE_REMOTE')) {
    define('RELEASE_REMOTE', defined('APP_UPDATE_REMOTE') ? (string) APP_UPDATE_REMOTE : 'origin');
}
if (!defined('RELEASE_BRANCH_PRODUCTION')) {
    define('RELEASE_BRANCH_PRODUCTION', 'production');
}
if (!defined('RELEASE_BRANCH_BETA')) {
    define('RELEASE_BRANCH_BETA', 'beta');
}

/** @return array<string, array{label:string, branch:string, summary:string}> */
function releaseChannels(): array
{
    return [
        'production' => ['label' => 'Production', 'branch' => RELEASE_BRANCH_PRODUCTION, 'summary' => 'Tested, stable releases. Recommended for a live system.'],
        'beta' => ['label' => 'Beta', 'branch' => RELEASE_BRANCH_BETA, 'summary' => 'Early access: new features first, changes more often, may include unfinished work. Use on a test or staging server.'],
    ];
}

function releaseChannelNormalize(?string $channel): string
{
    return isset(releaseChannels()[(string) $channel]) ? (string) $channel : 'production';
}

function releaseChannelBranch(string $channel): string
{
    return releaseChannels()[releaseChannelNormalize($channel)]['branch'];
}

/** The channel a checked-out branch belongs to (anything that is not the beta branch counts as production). */
function releaseChannelFromBranch(string $branch): string
{
    return $branch === RELEASE_BRANCH_BETA ? 'beta' : 'production';
}

/**
 * The git command line every update path uses (IT-DS-twin-R12, RR2). The checkout's own .git/config, .git/hooks and .git/info are writable
 * by whoever owns or shares the checkout, and git runs code named there (hooks, core.fsmonitor, core.sshCommand, remote.*.uploadpack,
 * filter.*.smudge/clean, credential.helper, include.path, ext:: URLs). With the update run as a more privileged user than the web user,
 * that would be a code-execution path. Nothing here can list every key that executes, so this is defence in depth: system and global
 * config are not read at all, the known command-running keys are pinned from the command line (which outranks the repository config), and
 * releaseGitRepoGuard() refuses to run git at all when the repository is not protected or its config names a command.
 * GIT_SSH_COMMAND / GIT_ASKPASS in the process environment (root-controlled, e.g. a deploy-key wrapper) are left alone.
 */
function releaseGitCmd(?string $dir = null): string
{
    // GIT_OPTIONAL_LOCKS=0: a command that only looks (status, diff) never takes index.lock, so a page view cannot get in an update's way
    return 'env GIT_CONFIG_NOSYSTEM=1 GIT_CONFIG_GLOBAL=/dev/null GIT_ATTR_NOSYSTEM=1 GIT_TERMINAL_PROMPT=0 GIT_OPTIONAL_LOCKS=0 git'
        . ' -c core.sshCommand=ssh -c credential.helper= -c protocol.ext.allow=never'
        . ' -c core.hooksPath=/dev/null -c core.fsmonitor=false' . releaseGitSafeDirectoryArg($dir);
}

/**
 * `-c safe.directory=<this checkout>` (IT-DS-twin-R12, review IR6). Because system and global config are not read (releaseGitCmd()), the
 * web user's own `safe.directory` entry is ignored and git refuses ("dubious ownership") every checkout whose worktree is owned by
 * someone else, as on hosts where the operator account owns the files. safe.directory is honoured from the command line (protected
 * scope), so the one checkout this call works on is named explicitly: the resolved real path of $dir only, never `*` and never a
 * value taken from the repository itself. releaseGitRepoGuard() still decides whether that checkout is safe to use at all.
 */
function releaseGitSafeDirectoryArg(?string $dir): string
{
    if ($dir === null || $dir === '') {
        return '';
    }
    $real = realpath($dir);
    if ($real === false || $real === '' || $real === '/' || $real[0] !== '/' || preg_match('/[\x00-\x1f*?\[\]!]/', $real) === 1) {
        return '';
    }

    return ' -c ' . escapeshellarg('safe.directory=' . $real);
}

/** releaseGitCmd() that also runs inside $dir (`-C`), for callers that used to depend on the process working directory. */
function releaseGitCmdIn(string $dir): string
{
    return releaseGitCmd($dir) . ' -C ' . escapeshellarg($dir);
}

/**
 * Config keys in a checkout's own .git/config that make git run a command (or pull one in from another file). Matched against the
 * lower-cased `section.[subsection.]key` names `git config --list` prints.
 */
const RELEASE_GIT_FORBIDDEN_KEYS = '/^(diff\.external|include\.path|includeif\..+|core\.(worktree|sshcommand|gitproxy|fsmonitor|hookspath|pager|editor|askpass|alternaterefscommand|attributesfile|excludesfile)'
    . '|filter\..+\.(smudge|clean|process)|remote\..+\.(uploadpack|receivepack|vcs|proxy)|credential(\..+)?\.(helper|username)|diff\..+\.(textconv|command)'
    . '|merge\..+\.driver|gpg(\..+)?\.program|url\..+\.(pushinsteadof|insteadof)|protocol\..+|sequence\.editor|ssh\.variant|alias\..+)$/';

function releaseGitRepairHint(string $dir): string
{
    // Never "change the owner or permissions": another account may already have written to it.
    return 'Do not change its owner or permissions by hand. See "When an update refuses the .git folder" in docs/DEPLOYMENT.md.';
}

/**
 * Whether the group write bit on $path lets someone other than $uid (or root) write. The rules are in deploy/lib/group_write_shared.py,
 * which the deploy scripts use too; anything that cannot be checked counts.
 */
function releaseGroupWriteShared(string $path, int $uid): bool
{
    $owner = function_exists('posix_getpwuid') ? posix_getpwuid($uid) : false;
    if ($owner === false) {
        return true;
    }
    $out = [];
    $code = 1;
    exec("printf '%s\\0' " . escapeshellarg($path) . ' | python3 -I ' . escapeshellarg(dirname(__DIR__) . '/deploy/lib/group_write_shared.py')
        . ' ' . escapeshellarg($owner['name']) . ' 2>/dev/null', $out, $code);

    return $code !== 0 || $out !== [];
}

/**
 * Refuse-to-run check before git is started as the checkout's owner (IT-DS-twin-RR2): null when safe, otherwise the reason.
 * .git and .git/config must be a real directory/regular file owned by the effective user and not writable by another account (a shared
 * writable .git lets another account plant config), and the local config must not carry any command-running key. The git calls themselves
 * additionally pin the usual suspects (releaseGitCmd()). There is no waiver: what to do with a refused repository is in docs/DEPLOYMENT.md.
 */
function releaseGitRepoGuard(string $dir): ?string
{
    $git = rtrim($dir, '/') . '/.git';
    $uid = function_exists('posix_geteuid') ? posix_geteuid() : null;
    foreach ([[$git, true], [$git . '/config', false]] as [$path, $isDir]) {
        $st = @lstat($path);
        if ($st === false) {
            return "$path is missing";
        }
        if (is_link($path) || ($isDir ? !is_dir($path) : !is_file($path))) {
            return "$path is a symlink or not a " . ($isDir ? 'directory' : 'regular file');
        }
        if ($uid !== null && $st['uid'] !== $uid) {
            return "$path is owned by uid {$st['uid']}, not the user running the update (uid $uid). " . releaseGitRepairHint($dir);
        }
        if (($st['mode'] & 0002) !== 0 || (($st['mode'] & 0020) !== 0 && releaseGroupWriteShared($path, $st['uid']))) {
            return sprintf('%s is writable by group or others (mode %04o); other accounts could plant git config that runs code. ', $path, $st['mode'] & 07777) . releaseGitRepairHint($dir);
        }
    }
    $out = [];
    $code = 1;
    exec('timeout ' . UPDATE_CHECK_GIT_SECONDS . ' ' . releaseGitCmd($dir) . ' -C ' . escapeshellarg($dir) . ' config --local --list 2>&1', $out, $code);
    if ($code === 124) {
        return releaseTooSlow('answer', UPDATE_CHECK_GIT_SECONDS);
    }
    if ($code !== 0) {
        return 'could not read the repository config: ' . trim(implode(' ', array_slice($out, 0, 2)));
    }
    foreach ($out as $line) {
        $key = strtolower(explode('=', $line, 2)[0]);
        if (preg_match(RELEASE_GIT_FORBIDDEN_KEYS, $key) === 1) {
            return "the repository config sets '$key', which can make git run a command; remove it from $git/config";
        }
    }

    return null;
}

/**
 * The `fetch` arguments (already shell-escaped) for the release remote. When /etc/rivetit/update-url (root-owned, not group/other-writable)
 * names the update URL, git is given that URL and an explicit refspec, so the web-writable remote.<name>.url / uploadpack settings are
 * not consulted; otherwise it is the remote name (the guard above has already refused command-running remote keys).
 */
function releaseGitFetchArgs(): string
{
    $f = '/etc/rivetit/update-url';
    $st = @lstat($f);
    if ($st !== false && is_file($f) && !is_link($f) && $st['uid'] === 0 && ($st['mode'] & 0022) === 0) {
        $url = trim((string) @file_get_contents($f, false, null, 0, 1024));
        if (preg_match('#^(https://[A-Za-z0-9._~:/@%-]+|ssh://[A-Za-z0-9._~:/@%-]+|[A-Za-z0-9._-]+@[A-Za-z0-9._-]+:[A-Za-z0-9._~/%-]+)$#', $url) === 1) {
            return 'fetch ' . escapeshellarg($url) . ' ' . escapeshellarg('+refs/heads/*:refs/remotes/' . RELEASE_REMOTE . '/*');
        }
    }

    return 'fetch ' . escapeshellarg(RELEASE_REMOTE);
}

/** What the page says when git did not answer in time. */
function releaseTooSlow(string $what, int $seconds): string
{
    return "The server was too slow: git did not $what within $seconds seconds. Nothing was changed. Try again.";
}

/**
 * Fetch the release remote under a time limit. Null when it worked, else what to tell the user; nothing in the checkout has
 * changed either way. The caller has run releaseGitRepoGuard().
 */
function releaseFetch(string $dir, int $seconds = UPDATE_FETCH_SECONDS): ?string
{
    $out = [];
    $code = 1;
    exec('timeout ' . $seconds . ' ' . releaseGitCmd($dir) . ' -C ' . escapeshellarg($dir) . ' ' . releaseGitFetchArgs() . ' 2>&1', $out, $code);
    if ($code === 0) {
        return null;
    }
    if ($code === 124) {
        return releaseTooSlow('finish fetching', $seconds);
    }

    return 'The new version could not be downloaded, so nothing was changed: ' . releaseGitErrorText($out);
}

/** Run a git command in $dir. @return array{0:int,1:list<string>} exit code and output lines */
function releaseGit(string $dir, string $args): array
{
    $out = [];
    $code = 1;
    exec(releaseGitCmd($dir) . ' -C ' . escapeshellarg($dir) . ' ' . $args . ' 2>&1', $out, $code);

    return [$code, $out];
}

/**
 * The nearest APP release tag reachable from $ref, for the Update page ("Release tag"): v26.10.26, or a legacy v1.52.0. Other
 * tag families in the repository (the endpoint agent's agent-v0.1.0-beta.1) are ignored: when two tags sit on one commit a plain
 * `git describe` shows whichever is newer, which put the agent's tag on the Update page of a server that was fully up to date.
 * @return string|null null when no app release tag is reachable
 */
function releaseDescribeTag(string $dir, string $ref): ?string
{
    [$code, $out] = releaseGit($dir, 'describe --tags --abbrev=0 --match ' . escapeshellarg('v[0-9]*') . ' ' . escapeshellarg($ref));
    $tag = trim((string) end($out));

    return $code === 0 && $tag !== '' ? $tag : null;
}

/**
 * Composer rewrites tracked files under vendor/ during an install or a maintenance run (vendor/composer/*, vendor/autoload.php and
 * others), so on a server they end up "modified" and git then refuses to switch branches or pull. They are generated from the
 * release, so every tracked file under vendor/ and plugins/vendor/ that differs from the commit is put back before the code changes.
 * Whole folders are restored together: an autoload.php that does not match vendor/composer makes every request fail.
 * Nothing outside those two folders is touched.
 *
 * @return list<string> the files that were restored
 */
function releaseResetGeneratedFiles(string $dir): array
{
    $restored = [];
    foreach (['vendor', 'plugins/vendor'] as $folder) {
        [$code, $out] = releaseGit($dir, '-c core.quotePath=false diff --name-only HEAD -- ' . escapeshellarg(':/' . $folder));
        $files = $code === 0 ? array_values(array_filter(array_map('trim', $out), static fn (string $f): bool => str_starts_with($f, $folder . '/'))) : [];
        if ($files === []) {
            continue;
        }
        [$code] = releaseGit($dir, 'checkout HEAD -- ' . escapeshellarg(':/' . $folder));
        if ($code === 0) {
            $restored = array_merge($restored, $files);
        }
    }

    return $restored;
}

function releaseCurrentBranch(string $dir): string
{
    [$code, $out] = releaseGit($dir, 'rev-parse --abbrev-ref HEAD');

    return $code === 0 ? trim((string) ($out[0] ?? '')) : '';
}

/** The configured channel, or (when none is stored yet) the one the checked-out branch belongs to. */
function releaseChannelConfigured($mysqli, string $dir): string
{
    $stored = null;
    if ($mysqli instanceof \mysqli) {
        // Before the database update that adds the column has run (the code is deployed first), the query fails; with PHP 8.1+ that
        // is an exception, not a false return, so it must be caught or the Update page - the page that runs the update - goes blank.
        try {
            $res = mysqli_query($mysqli, "SELECT config_release_channel FROM settings WHERE company_id = 1 LIMIT 1");
            $row = $res ? mysqli_fetch_assoc($res) : null;
            $stored = $row['config_release_channel'] ?? null;
        } catch (\Throwable $e) {
            $stored = null;
        }
    }

    return $stored !== null && $stored !== '' ? releaseChannelNormalize($stored) : releaseChannelFromBranch(releaseCurrentBranch($dir));
}

/**
 * Where this checkout stands against a channel, from refs already fetched (it does not fetch).
 *
 * @return array{channel:string, branch:string, current_branch:string, ref:string, ref_exists:bool, same_branch:bool, behind:int, ahead:int, can_switch:bool, reason:string}
 */
function releaseChannelStatus(string $dir, string $channel): array
{
    $channel = releaseChannelNormalize($channel);
    $branch = releaseChannelBranch($channel);
    $ref = RELEASE_REMOTE . '/' . $branch;
    $current = releaseCurrentBranch($dir);
    $st = ['channel' => $channel, 'branch' => $branch, 'current_branch' => $current, 'ref' => $ref, 'ref_exists' => false,
        'same_branch' => $current === $branch, 'behind' => 0, 'ahead' => 0, 'can_switch' => false, 'reason' => ''];

    [$code] = releaseGit($dir, 'rev-parse --verify --quiet ' . escapeshellarg($ref . '^{commit}'));
    if ($code !== 0) {
        $st['reason'] = "The $ref branch is not available yet (the server could not reach the repository, or the channel has no releases).";

        return $st;
    }
    $st['ref_exists'] = true;
    [$code, $out] = releaseGit($dir, 'rev-list --left-right --count HEAD...' . escapeshellarg($ref));
    if ($code === 0 && preg_match('/^(\d+)\s+(\d+)/', (string) ($out[0] ?? ''), $m)) {
        $st['ahead'] = (int) $m[1];   // commits here that the channel does not have
        $st['behind'] = (int) $m[2];  // commits the channel has that this server does not
    }
    if ($st['same_branch'] || $st['ahead'] === 0) {
        $st['can_switch'] = true;
    } else {
        $st['reason'] = "This server is running {$st['ahead']} " . ((int) $st['ahead'] === 1 ? 'change' : 'changes') . " that the " . releaseChannels()[$channel]['label'] . ' channel does not have yet. Switching now would install older code on a newer database, so it is blocked until that channel catches up.';
    }

    return $st;
}

/**
 * Put the checkout on the channel's branch (it never discards work: a checkout that would overwrite local changes is refused by git).
 * The caller then updates the code (git pull) as usual.
 *
 * @return array{ok:bool, switched:bool, message:string, restored?:list<string>}
 */
function releaseChannelEnsureBranch(string $dir, string $channel): array
{
    $st = releaseChannelStatus($dir, $channel);
    if ($st['same_branch']) {
        return ['ok' => true, 'switched' => false, 'message' => ''];
    }
    if (!$st['ref_exists'] || !$st['can_switch']) {
        return ['ok' => false, 'switched' => false, 'message' => $st['reason']];
    }
    $restored = releaseResetGeneratedFiles($dir);
    $branch = escapeshellarg($st['branch']);
    [$exists] = releaseGit($dir, 'rev-parse --verify --quiet ' . escapeshellarg('refs/heads/' . $st['branch']));
    [$code, $out] = $exists === 0
        ? releaseGit($dir, 'checkout ' . $branch)
        : releaseGit($dir, 'checkout -b ' . $branch . ' --track ' . escapeshellarg($st['ref']));
    if ($code !== 0) {
        return ['ok' => false, 'switched' => false, 'message' => 'Could not switch to the ' . $st['branch'] . ' branch: ' . trim(implode(' ', array_slice(array_filter(array_map('trim', $out)), 0, 2)))];
    }
    // An existing local branch can be behind the channel: bring it level straight away so the server is never left on older code.
    if ($exists === 0) {
        [$code, $out] = releaseGit($dir, 'merge --ff-only ' . escapeshellarg($st['ref']));
        if ($code !== 0) {
            releaseGit($dir, 'checkout ' . escapeshellarg($st['current_branch']));

            return ['ok' => false, 'switched' => false, 'message' => 'The local ' . $st['branch'] . ' branch could not be brought up to date, so nothing was changed: ' . trim(implode(' ', array_slice(array_filter(array_map('trim', $out)), 0, 2)))];
        }
    }

    return ['ok' => true, 'switched' => true, 'message' => 'Switched to the ' . $st['branch'] . ' branch.', 'restored' => $restored];
}

/**
 * The lock every change to this checkout takes. Never "fails open": when the lock file cannot be opened the caller must not go on.
 *
 * @return resource|null the held lock (released when it goes out of scope), or null with the reason in $problem
 */
function releaseUpdateLock(string $dir, ?string &$problem = null)
{
    $path = rtrim($dir, '/') . '/.git/rivetit-update.lock';
    $lock = @fopen($path, 'c');
    if ($lock === false) {
        $problem = "The update lock file $path could not be opened, so another update could not be kept out. Nothing was changed. Check that the user running the update can write that file.";

        return null;
    }
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        $problem = 'Another update is already running. Wait for it to finish, then look at this page again.';

        return null;
    }

    return $lock;
}

/** The message for a releaseGitRepoGuard() reason (a time limit already says that nothing was changed). */
function releaseRefusal(string $reason): string
{
    return str_starts_with($reason, 'The server was too slow') ? $reason : 'Update refused: ' . $reason . '. Nothing was changed.';
}

/**
 * Update the code from the release channel, then ALWAYS run $postUpdate (composer install) - whether the update worked, was
 * refused, or git failed half way - so the generated autoloader in vendor/ is never left pointing at a different class than the
 * files beside it. Order matters:
 *
 *   1. fetch, move onto the channel's branch (forward only)
 *   2. unless $force: fast-forward check; a diverged or ahead checkout is refused BEFORE anything is touched
 *   3. only then restore the generated vendor files (together) and `git merge --ff-only` (or reset --hard when $force)
 *   4. finally: $postUpdate() on every one of those exits
 *
 * @param callable():array $postUpdate returns ['ok'=>bool,'message'=>string] (rivetit_composer_install)
 * @return array{ok:bool, switched:bool, message:string, git_message:string, post:array}
 */
function releaseApplyUpdate(string $dir, string $channel, bool $force, callable $postUpdate): array
{
    // One update of this checkout at a time, from the page or the command line. The lock ends with the process that holds it.
    $lock = releaseUpdateLock($dir, $lockProblem);
    if ($lock === null) {
        // A checkout the guard refuses (missing or foreign .git) is the more useful reason when there is one.
        $refuse = releaseGitRepoGuard($dir);

        return ['ok' => false, 'switched' => false, 'refused' => true, 'git_message' => '', 'post' => ['ok' => true, 'message' => 'not run'],
            'message' => $refuse !== null ? releaseRefusal($refuse) : $lockProblem];
    }
    $post = ['ok' => false, 'message' => 'not run'];
    $res = [];
    try {
        $res = releaseApplyUpdateGit($dir, $channel, $force);
    } finally {
        // A refused update (unprotected .git, command-running config) must not go on to run composer from that checkout either.
        if (($res['refused'] ?? false) !== true) { try {
            $post = $postUpdate();
        } catch (\Throwable $e) {
            $post = ['ok' => false, 'message' => 'post-update step threw: ' . $e->getMessage()];
        } }
    }
    $res['post'] = $post;

    return $res;
}

/**
 * What went wrong, out of git's output: the fatal:/error: lines with what follows them. The first lines of a pull are only the download report,
 * which used to be all that was shown.
 *
 * @param list<string> $out
 */
function releaseGitErrorText(array $out): string
{
    $lines = array_values(array_filter(array_map('trim', $out), static fn (string $l): bool => $l !== ''));
    foreach ($lines as $i => $line) {
        if (preg_match('/^(fatal|error):/', $line) === 1) {
            return implode(' ', array_slice($lines, $i, 4));
        }
    }

    return implode(' ', array_slice($lines, -3));
}

/** A lock git left behind is this old at least before it is offered for removal. */
const RELEASE_LOCK_MIN_AGE_S = 600;

/** Is a git process alive on this server? null when that cannot be seen. */
function releaseGitRunning(string $proc = '/proc'): ?bool
{
    // With /proc hiding other users' processes (hidepid), "no git running" cannot be known: process 1 is then unreadable or absent.
    $hidden = @file_get_contents($proc . '/1/comm') === false;
    $seen = false;
    foreach (glob($proc . '/[0-9]*/comm') ?: [] as $f) {
        $name = @file_get_contents($f);
        if ($name === false) {
            continue;
        }
        $seen = true;
        if (preg_match('/^git(-[a-z-]+)?$/', trim($name)) === 1) {
            return true;
        }
    }

    return $seen && !$hidden ? false : null;
}

/**
 * The checkout's .git/index.lock, when there is one. 'removable' only when it is a plain empty file, older than RELEASE_LOCK_MIN_AGE_S, and no
 * git process is running.
 *
 * @return array{path:string,age:int,removable:bool,why:string}|null
 */
function releaseIndexLock(string $dir, string $proc = '/proc'): ?array
{
    $path = rtrim($dir, '/') . '/.git/index.lock';
    clearstatcache(true, $path);
    $st = @lstat($path);
    if ($st === false) {
        return null;
    }
    $age = max(0, time() - $st['mtime']);
    $why = '';
    if (is_link($path) || !is_file($path) || $st['size'] !== 0) {
        $why = 'it is not the empty file a stopped git leaves behind';
    } elseif ($age < RELEASE_LOCK_MIN_AGE_S) {
        $why = 'it is only a moment old, so something may still be working';
    } elseif (releaseGitRunning($proc) !== false) {
        $why = 'a git process is running, or this server does not show whether one is';
    }

    return ['path' => $path, 'age' => $age, 'removable' => $why === '', 'why' => $why];
}

/** Removes exactly that file, holding the update lock, after the same checks again. True when it is gone. */
function releaseRemoveIndexLock(string $dir, string $proc = '/proc'): bool
{
    if (releaseGitRepoGuard($dir) !== null) {
        return false;
    }
    $held = releaseUpdateLock($dir);
    if ($held === null) {
        return false;
    }
    try {
        $lock = releaseIndexLock($dir, $proc);

        return $lock !== null && $lock['removable'] && @unlink($lock['path']);
    } finally {
        fclose($held);
    }
}

/** The git half of releaseApplyUpdate(). @return array{ok:bool, switched:bool, message:string, git_message:string, post:array} */
function releaseApplyUpdateGit(string $dir, string $channel, bool $force): array
{
    $res = ['ok' => false, 'switched' => false, 'message' => '', 'git_message' => '', 'post' => ['ok' => false, 'message' => 'not run']];
    $branch = releaseChannelBranch($channel);
    $ref = RELEASE_REMOTE . '/' . $branch;
    $refuse = releaseGitRepoGuard($dir);
    if ($refuse !== null) {
        $res['message'] = releaseRefusal($refuse);
        $res['refused'] = true;
        return $res;
    }
    // Stop here when the fetch failed: a force update would otherwise reset to the old refs and report success.
    if (($problem = releaseFetch($dir)) !== null) {
        $res['message'] = $problem;
        return $res;
    }

    $ensure = releaseChannelEnsureBranch($dir, $channel);
    if (!$ensure['ok']) {
        $res['message'] = $ensure['message'];
        return $res;
    }
    $res['switched'] = $ensure['switched'];
    $res['restored'] = $ensure['restored'] ?? [];

    $st = releaseChannelStatus($dir, $channel);
    if (!$st['ref_exists']) {
        $res['message'] = $st['reason'];
        return $res;
    }
    if (!$force && $st['ahead'] > 0 && $st['behind'] > 0) {
        // Diverged: not a fast-forward, pulling would need a merge. Refuse without touching any file.
        $res['message'] = "This server has {$st['ahead']} commit(s) that $ref does not have and $ref has {$st['behind']} that it does not, so the update cannot fast-forward. Nothing was changed. Merge or push those commits first, or use Advanced: force update to discard them.";
        return $res;
    }

    $res['restored'] = array_values(array_unique(array_merge($res['restored'], releaseResetGeneratedFiles($dir))));
    if ($force) {
        [$code, $out] = releaseGit($dir, 'reset --hard ' . escapeshellarg($ref));
    } else {
        // Already fetched, so this is local. Deliberately no time limit: git killed half way would leave a mixed tree.
        [$code, $out] = releaseGit($dir, 'merge --ff-only ' . escapeshellarg($ref));
    }
    $res['git_message'] = trim(implode("\n", $out));
    if ($code !== 0) {
        $res['message'] = releaseGitErrorText($out);
        return $res;
    }
    $res['ok'] = true;
    return $res;
}
