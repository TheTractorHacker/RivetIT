<?php
/*
 * Installs the PHP dependencies after the app code was updated. The in-app Update runs `git pull`, and vendor/ only
 * carries part of the packages (RivetCore and others come from composer), so without this step an updated install
 * would be missing classes until someone ran `composer install` by hand (deploy/update.sh already does).
 *
 * Returns ['ok' => bool, 'skipped' => bool, 'message' => string]. Never throws; a failure is reported, not fatal.
 */
function rivetit_composer_install(string $root): array
{
    if (!is_file($root . '/composer.json')) {
        return ['ok' => true, 'skipped' => true, 'message' => ''];
    }
    $php = '';
    foreach (['/usr/bin/php', '/usr/local/bin/php'] as $candidate) {
        if (is_executable($candidate)) { $php = $candidate; break; }
    }
    $composer = '';
    foreach (['/usr/local/bin/composer', '/usr/bin/composer'] as $candidate) {
        if (is_file($candidate)) { $composer = $candidate; break; }
    }
    if ($php === '' || $composer === '') {
        return ['ok' => false, 'skipped' => false, 'message' => 'composer was not found on this server'];
    }
    // The web server user usually has no home directory, so give composer a private one. The name is random and the
    // directory is created fresh (mkdir fails if it already exists), so another local user cannot pre-create it to feed
    // composer a config or plugin; it is removed afterwards. Plugins and scripts are off for this step.
    $home = rtrim(sys_get_temp_dir(), '/') . '/rivetit-composer-' . bin2hex(random_bytes(8));
    if (!@mkdir($home, 0700)) {
        return ['ok' => false, 'skipped' => false, 'message' => 'could not create a private composer home directory'];
    }
    @set_time_limit(0);
    $output = [];
    $code = 1;
    exec('cd ' . escapeshellarg($root) . ' && COMPOSER_HOME=' . escapeshellarg($home) . ' COMPOSER_NO_INTERACTION=1 '
        . escapeshellarg($php) . ' ' . escapeshellarg($composer) . ' install --no-dev --no-plugins --no-scripts --no-interaction 2>&1', $output, $code);
    rivetit_composer_remove_dir($home);
    if ($code === 0) {
        $problem = rivetit_core_version_problem($root);
        return ['ok' => $problem === '', 'skipped' => false, 'message' => $problem];
    }
    $tail = trim(implode(' ', array_slice(array_filter(array_map('trim', $output)), -3)));
    return ['ok' => false, 'skipped' => false, 'message' => substr($tail !== '' ? $tail : 'composer exited with code ' . $code, 0, 300)];
}

/** Removes the private composer home created above. Only ever called with that directory. */
function rivetit_composer_remove_dir(string $dir): void
{
    if (strpos(basename($dir), 'rivetit-composer-') !== 0 || !is_dir($dir) || is_link($dir)) {
        return;
    }
    $items = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        $item->isDir() && !$item->isLink() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
}

/**
 * '' when the RivetCore on disk is the one composer.lock asks for, otherwise what is wrong. It reads the folder itself (the newest
 * numbered heading of Core's CHANGELOG.md), because composer's own list can say "installed" about files it never replaced.
 * No lock, or nothing comparable in it (a branch pin without an alias): ''.
 */
function rivetit_core_version_problem(string $root): string
{
    $lock = json_decode((string) @file_get_contents($root . '/composer.lock'), true);
    $want = '';
    foreach ($lock['packages'] ?? [] as $package) {
        if (($package['name'] ?? '') === 'rivet/rivet-core') {
            $want = (string) ($package['version'] ?? '');
        }
    }
    foreach ($lock['aliases'] ?? [] as $alias) {
        if (($alias['package'] ?? '') === 'rivet/rivet-core' && ($alias['version'] ?? '') === $want) {
            $want = (string) ($alias['alias'] ?? $want);
        }
    }
    $want = preg_replace('/^v/', '', $want);
    if (preg_match('/^\d+\.\d+\.\d+/', $want) !== 1) {
        return '';
    }
    $log = (string) @file_get_contents($root . '/vendor/rivet/rivet-core/CHANGELOG.md');
    $have = preg_match('/^##\s+\[?v?(\d+\.\d+\.\d+(?:-[0-9A-Za-z.]+)?)/m', $log, $m) === 1 ? $m[1] : '';
    if ($have !== '' && strcasecmp($have, $want) === 0) {
        return '';
    }

    return 'RivetCore on this server is ' . ($have === '' ? 'missing' : $have) . ' but this version of RivetIT needs ' . $want
        . '. Run "composer install --no-dev" in the install folder (if it says there is nothing to install: "composer reinstall rivet/rivet-core").';
}

/**
 * '' when composer finished its last run here, otherwise what is missing. Composer lists a package in installed.json only once it has
 * installed it, so a locked package that is not listed means the package step failed or was stopped half way.
 */
function rivetit_packages_unfinished(string $root): string
{
    $lock = json_decode((string) @file_get_contents($root . '/composer.lock'), true);
    if (!is_array($lock)) {
        return '';
    }
    $installed = json_decode((string) @file_get_contents($root . '/vendor/composer/installed.json'), true);
    $have = array_column($installed['packages'] ?? [], 'name');
    $missing = array_diff(array_column($lock['packages'] ?? [], 'name'), $have);

    return $missing === [] ? '' : count($missing) . ' PHP package(s) were not installed: the last update did not finish.';
}

/**
 * rivetit_core_version_problem() for every page request: the answer only changes when composer.lock or Core's changelog does, so a
 * signed-in session remembers a good result and the files are not read again.
 */
function rivetit_core_version_problem_cached(string $root): string
{
    $key = (int) @filemtime($root . '/composer.lock') . ':' . (int) @filemtime($root . '/vendor/rivet/rivet-core/CHANGELOG.md');
    if (($_SESSION['rivetit_core_ok'] ?? '') === $key) {
        return '';
    }
    $problem = rivetit_core_version_problem($root);
    if ($problem === '') {
        $_SESSION['rivetit_core_ok'] = $key;
    }

    return $problem;
}
