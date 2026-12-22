<?php
/*
 * Installs the PHP dependencies after the app code was updated. The in-app Update runs `git pull`, and vendor/ only
 * carries part of the packages (RivetCore and others come from composer), so without this step an updated install
 * would be missing classes until someone ran `composer install` by hand (deploy/update.sh already does).
 *
 * Returns ['ok' => bool, 'skipped' => bool, 'message' => string]. Never throws; a failure is reported, not fatal.
 */
function rivetit_composer_install(string $root, string $composer = ''): array
{
    if (!is_file($root . '/composer.json')) {
        return ['ok' => true, 'skipped' => true, 'message' => ''];
    }
    $php = '';
    foreach (['/usr/bin/php', '/usr/local/bin/php'] as $candidate) {
        if (is_executable($candidate)) { $php = $candidate; break; }
    }
    if ($composer === '') {   // only the update-path test names one
        foreach (['/usr/local/bin/composer', '/usr/bin/composer'] as $candidate) {
            if (is_file($candidate)) { $composer = $candidate; break; }
        }
    }
    if ($php === '' || $composer === '') {
        return ['ok' => false, 'skipped' => false, 'message' => 'composer was not found on this server'];
    }
    // Two updates at once would write into the same folder.
    $lock = @fopen($root . '/composer.json', 'r');
    if ($lock !== false && !flock($lock, LOCK_EX | LOCK_NB)) {
        fclose($lock);
        return ['ok' => false, 'skipped' => false, 'message' => 'another update is installing packages right now'];
    }
    // The web server user usually has no home directory, so give composer a private one. The name is random and the
    // directory is created fresh (mkdir fails if it already exists), so another local user cannot pre-create it to feed
    // composer a config or plugin; it is removed afterwards. Plugins and scripts are off for this step.
    $home = rtrim(sys_get_temp_dir(), '/') . '/rivetit-composer-' . bin2hex(random_bytes(8));
    if (!@mkdir($home, 0700)) {
        return ['ok' => false, 'skipped' => false, 'message' => 'could not create a private composer home directory'];
    }
    @set_time_limit(0);
    $run = static function (string $vendor) use ($root, $home, $php, $composer): string {
        $output = [];
        $code = 1;
        exec('cd ' . escapeshellarg($root) . ' && COMPOSER_HOME=' . escapeshellarg($home) . ' COMPOSER_VENDOR_DIR=' . escapeshellarg($vendor)
            . ' COMPOSER_NO_INTERACTION=1 ' . escapeshellarg($php) . ' ' . escapeshellarg($composer) . ' install --no-dev --no-plugins --no-scripts --no-interaction 2>&1', $output, $code);
        if ($code === 0) {
            return rivetit_core_version_problem($root, $vendor);
        }
        $tail = trim(implode(' ', array_slice(array_filter(array_map('trim', $output)), -3)));

        return substr($tail !== '' ? $tail : 'composer exited with code ' . $code, 0, 300);
    };
    $problem = rivetit_composer_install_staged($root, $run);
    rivetit_composer_remove_dir($home);

    return ['ok' => $problem === '', 'skipped' => false, 'message' => $problem];
}

/**
 * Composer works on a copy of vendor/ (vendor-next) that replaces vendor/ only when it has finished, so a run that fails or is killed leaves
 * the folder the site is using as it was. Where the folder cannot be swapped (a link, a mount, another owner) composer works in vendor/ itself.
 * $run installs into the named folder and returns '' or what went wrong.
 */
function rivetit_composer_install_staged(string $root, callable $run): string
{
    $live = $root . '/vendor';
    $next = $root . '/vendor-next';
    $old = $root . '/vendor-old';
    rivetit_composer_remove_dir($next);
    rivetit_composer_remove_dir($old);
    if (!is_dir($live) || is_link($live) || !is_writable($root) || !function_exists('posix_geteuid') || fileowner($live) !== posix_geteuid()) {
        return $run('vendor');
    }
    $output = [];
    $code = 1;
    exec('cp -a ' . escapeshellarg($live) . ' ' . escapeshellarg($next) . ' 2>&1', $output, $code);
    if ($code !== 0) {
        rivetit_composer_remove_dir($next);

        return 'could not copy vendor/ to install into (is the disk full?). Nothing was changed.';
    }
    $problem = $run('vendor-next');
    if ($problem !== '') {
        rivetit_composer_remove_dir($next);

        return $problem;
    }
    if (!@rename($live, $old)) {
        rivetit_composer_remove_dir($next);

        return $run('vendor');
    }
    if (!@rename($next, $live)) {
        @rename($old, $live);
        rivetit_composer_remove_dir($next);

        return 'could not put the new packages in place. Nothing was changed.';
    }
    rivetit_composer_remove_dir($old);

    return '';
}

/**
 * '' when vendor/autoload.php can be loaded. Composer removes a package before it puts the new one there; stopped in between, the autoloader
 * names a file that is not there and every request would fail on it.
 */
function rivetit_autoload_problem(string $root): string
{
    $vendor = $root . '/vendor';
    if (!is_file($vendor . '/autoload.php') || !is_file($vendor . '/composer/autoload_real.php')) {
        return 'the PHP package loader is missing';
    }
    try {
        $files = is_file($vendor . '/composer/autoload_files.php') ? require $vendor . '/composer/autoload_files.php' : [];
    } catch (\Throwable $e) {
        return 'the PHP package loader is incomplete';
    }
    foreach (is_array($files) ? $files : [] as $file) {
        if (!is_file($file)) {
            return 'a PHP package is missing';
        }
    }

    return '';
}

/** Removes the private composer home or a staging copy of vendor/. Only ever called with those. */
function rivetit_composer_remove_dir(string $dir): void
{
    if (preg_match('/^(rivetit-composer-|vendor-(next|old)$)/', basename($dir)) !== 1 || !is_dir($dir) || is_link($dir)) {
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
function rivetit_core_version_problem(string $root, string $vendor = 'vendor'): string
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
    $log = (string) @file_get_contents($root . '/' . $vendor . '/rivet/rivet-core/CHANGELOG.md');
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
