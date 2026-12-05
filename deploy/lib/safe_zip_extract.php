<?php

declare(strict_types=1);

/**
 * RivetIT - hardened zip extraction for deploy/restore_admin_zip.sh. Runs as root from the root-owned tooling copy
 * (/usr/local/lib/rivetit/deploy/lib), so it requires NOTHING from the application tree: it used to require_once the app's
 * setup/setup_functions.php, which the web user can rewrite (IT-DS-28). The extraction logic is a port of safeExtractZip() there
 * (same checks: absolute/drive paths rejected, ".." normalised, boundary re-checked with realpath() before and after each write,
 * symlink entries rejected), with a stricter boundary test (the root plus a path separator, so /tmp/x never admits /tmp/xy).
 *
 * It is used for BOTH zips the restore opens: the outer admin-panel backup zip and the nested uploads.zip whose contents are
 * rsync'd into the live web tree. Deliberately no extension blocklist or size caps: a genuine backup can hold any historic attachment.
 *
 * Usage:   php safe_zip_extract.php <zip_path> <dest_dir>
 * Exit:    0 success ("OK"), 1 usage / setup error, 2 the zip cannot be opened, 3 an entry was rejected (reason on stderr).
 */

function rivetit_safe_extract_zip(ZipArchive $zip, string $destDir): void
{
    if (!is_dir($destDir) && !mkdir($destDir, 0700, true)) {
        throw new RuntimeException('Failed to create the destination directory');
    }
    $rootReal = realpath($destDir);
    if ($rootReal === false) {
        throw new RuntimeException('Failed to resolve the destination');
    }
    $inside = static fn (string $p): bool => $p === $rootReal || str_starts_with($p, $rootReal . DIRECTORY_SEPARATOR);

    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if ($name === false || $name === '' || str_starts_with($name, '__MACOSX/')
            || preg_match('#/\.DS_Store$#i', $name) === 1 || preg_match('#/Thumbs\.db$#i', $name) === 1) {
            continue;
        }
        if (preg_match('#^(?:/|\\\\|[a-zA-Z]:[\\\\/])#', $name) === 1) {
            throw new RuntimeException("Invalid absolute/drive path in zip: $name");
        }
        $norm = [];
        foreach ((array) preg_split('#[\\\\/]#', $name) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..') {
                array_pop($norm);
                continue;
            }
            $norm[] = $seg;
        }
        $safeRel = implode(DIRECTORY_SEPARATOR, $norm);
        if ($safeRel === '') {
            continue;
        }

        $isDir = str_ends_with($name, '/');
        $target = $rootReal . DIRECTORY_SEPARATOR . $safeRel;
        $parent = dirname($target);
        if (!is_dir($parent) && !mkdir($parent, 0700, true)) {
            throw new RuntimeException("Failed to create $parent");
        }
        $parentReal = realpath($parent);
        if ($parentReal === false || !$inside($parentReal)) {
            throw new RuntimeException("Path traversal detected (parent) for $name");
        }

        if ($isDir) {
            if (!is_dir($target) && !mkdir($target, 0700, true)) {
                throw new RuntimeException("Failed to mkdir $target");
            }
            $dirReal = realpath($target);
            if ($dirReal === false || !$inside($dirReal)) {
                @rmdir($target);
                throw new RuntimeException("Boundary check failed (dir) for $name");
            }
            continue;
        }

        if (is_link($target)) {
            throw new RuntimeException("Symlink in the destination for $name");
        }
        $fp = $zip->getStream($name);
        if ($fp === false) {
            throw new RuntimeException("Failed to read $name from zip");
        }
        $out = fopen($target, 'wb');
        if ($out === false) {
            fclose($fp);
            throw new RuntimeException("Failed to create $target");
        }
        stream_copy_to_stream($fp, $out);
        fclose($fp);
        fclose($out);
        @chmod($target, 0640);

        $real = realpath($target);
        if ($real === false || !str_starts_with($real, $rootReal . DIRECTORY_SEPARATOR)) {
            @unlink($target);
            throw new RuntimeException("Boundary check failed (file) for $name");
        }
        if (is_link($target)) {
            @unlink($target);
            throw new RuntimeException("Symlink detected in archive: $name");
        }
    }
}

if (PHP_SAPI !== 'cli') {
    exit(1);
}
if ($argc !== 3) {
    fwrite(STDERR, "Usage: php safe_zip_extract.php <zip_path> <dest_dir>\n");
    exit(1);
}
[, $zipPath, $destDir] = $argv;
if (!is_file($zipPath)) {
    fwrite(STDERR, "Zip file not found: $zipPath\n");
    exit(1);
}
if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "PHP's ZipArchive class is not available (php-zip extension missing).\n");
    exit(1);
}
$zip = new ZipArchive();
$openResult = $zip->open($zipPath);
if ($openResult !== true) {
    fwrite(STDERR, "Failed to open zip '$zipPath' (ZipArchive error code $openResult).\n");
    exit(2);
}
try {
    rivetit_safe_extract_zip($zip, $destDir);
} catch (Throwable $e) {
    $zip->close();
    fwrite(STDERR, 'Extraction rejected: ' . $e->getMessage() . "\n");
    exit(3);
}
$zip->close();
echo "OK\n";
exit(0);
