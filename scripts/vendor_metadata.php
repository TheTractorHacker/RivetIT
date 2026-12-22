<?php
/*
 * The tracked vendor/composer/installed.json and installed.php may only list packages whose files are tracked too.
 *
 * Composer decides what to install by comparing composer.lock with installed.json, not with the folders on disk, and Update App
 * restores the tracked copy before it pulls. A package listed there but not shipped in git is therefore "already installed" at
 * whatever version the file says, and a server keeps the old files it has.
 *
 * After any `composer update` / `composer require`, run `php scripts/vendor_metadata.php` and commit the result.
 * `--check` changes nothing: it reads the copies git has and exits 1 if they list an untracked package (CI).
 */
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = dirname(__DIR__);
$check = in_array('--check', $argv, true);

exec('git -C ' . escapeshellarg($root) . ' ls-files vendor', $tracked, $code);
if ($code !== 0 || $tracked === []) {
    fwrite(STDERR, "vendor_metadata: could not list the tracked vendor files (is this a git checkout?)\n");
    exit(1);
}

$read = static function (string $path) use ($root, $check): string {
    if (!$check) {
        return (string) file_get_contents("$root/$path");
    }
    $out = shell_exec('git -C ' . escapeshellarg($root) . ' show ' . escapeshellarg(":$path"));

    return (string) $out;
};
$shipped = static function (string $name) use ($tracked): bool {
    foreach ($tracked as $file) {
        if (str_starts_with($file, "vendor/$name/")) {
            return true;
        }
    }

    return false;
};

$json = json_decode($read('vendor/composer/installed.json'));
if (!is_object($json) || !isset($json->packages)) {
    fwrite(STDERR, "vendor_metadata: vendor/composer/installed.json could not be read\n");
    exit(1);
}
$unshipped = [];
$kept = [];
foreach ($json->packages as $package) {
    if ($shipped($package->name)) {
        $kept[] = $package;
    } else {
        $unshipped[$package->name] = true;
    }
}

// installed.php: the same packages, when they are listed there with a folder of their own (provided/replaced names have none).
$php = $read('vendor/composer/installed.php');
preg_match_all("/^        '([^']+)' => array\(\n(?:            .*\n|                .*\n)*?        \),\n/m", $php, $blocks, PREG_SET_ORDER);
foreach ($blocks as [$block, $name]) {
    if (str_contains($block, "'install_path'") && str_contains($name, '/') && !str_contains($block, "__DIR__ . '/../../'") && !$shipped($name)) {
        $unshipped[$name] = true;
        $php = str_replace($block, '', $php);
    }
}

if ($unshipped === []) {
    echo "vendor_metadata: every listed package ships its files\n";
    exit(0);
}
$names = implode(', ', array_keys($unshipped));
if ($check) {
    fwrite(STDERR, "vendor_metadata: listed in the tracked vendor/composer files but not tracked: $names\nRun: php scripts/vendor_metadata.php\n");
    exit(1);
}
$json->packages = $kept;
file_put_contents("$root/vendor/composer/installed.json", json_encode($json, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
file_put_contents("$root/vendor/composer/installed.php", $php);
echo "vendor_metadata: removed $names\n";
