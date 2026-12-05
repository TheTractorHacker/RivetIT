<?php

declare(strict_types=1);

/**
 * RivetIT - verify an extracted admin-zip backup (IT-DS-8). Run by deploy/restore_admin_zip.sh as root from the root-owned tooling copy.
 * Standalone on purpose: it requires NOTHING from the application tree (IT-DS-28). Keep the canonical form in step with
 * src/Recovery/BackupIntegrity.php.
 *
 *   RIVETIT_INTEGRITY_KEY=<settings key> php backup_integrity_verify.php <extracted-dir>
 *
 * Prints exactly one word and exits: OK (0), MISMATCH (3: a signature exists but does not match these files under this key),
 * UNSIGNED (4: no usable signature entry), ERROR (2: bad usage / no key). The key comes from the environment, never from argv.
 */

const CONTEXT = 'rivetit-backup-integrity-v1';
const ENTRY = 'backup-integrity.json';

$dir = $argv[1] ?? '';
$key = getenv('RIVETIT_INTEGRITY_KEY');
if (!is_string($dir) || $dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "usage: backup_integrity_verify.php <extracted-dir>\n");
    echo "ERROR\n";
    exit(2);
}
$root = rtrim($dir, '/');
$sigFile = $root . '/' . ENTRY;
if (!is_file($sigFile) || is_link($sigFile)) {
    echo "UNSIGNED\n";
    exit(4);
}
$sig = json_decode((string) file_get_contents($sigFile), true);
if (!is_array($sig) || ($sig['v'] ?? null) !== 1 || ($sig['alg'] ?? null) !== 'HMAC-SHA256'
    || !is_string($sig['hmac'] ?? null) || preg_match('/^[0-9a-f]{64}$/', $sig['hmac']) !== 1) {
    echo "UNSIGNED\n";
    exit(4);
}
if (!is_string($key) || $key === '') {
    fwrite(STDERR, "no key given\n");
    echo "ERROR\n";
    exit(2);
}

$hashes = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::LEAVES_ONLY);
foreach ($it as $f) {
    $path = $f->getPathname();
    $name = substr($path, strlen($root) + 1);
    if ($name === ENTRY) {
        continue;
    }
    if (is_link($path) || !is_file($path)) {
        echo "MISMATCH\n";   // a symlink or special file is never part of a genuine backup
        exit(3);
    }
    $h = hash_file('sha256', $path);
    if ($h === false) {
        echo "MISMATCH\n";
        exit(3);
    }
    $hashes[$name] = $h;
}
$names = array_map('strval', array_keys($hashes));
sort($names, SORT_STRING);
$canon = CONTEXT . "\n";
foreach ($names as $n) {
    $canon .= $n . "\t" . $hashes[$n] . "\n";
}
$want = hash_hmac('sha256', $canon, hash_hmac('sha256', CONTEXT, $key, true));
if (hash_equals($want, $sig['hmac'])) {
    echo "OK\n";
    exit(0);
}
echo "MISMATCH\n";
exit(3);
