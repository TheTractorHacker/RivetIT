<?php

declare(strict_types=1);

/*
 * RivetIT - what a restore takes from a backup's uploads/. Used by deploy/restore.sh and by the setup wizard, on an unpacked private copy.
 *
 * A backup never supplies anything the web server would run or read as configuration: those files are left out, and uploads/' guard files
 * (index.php, .htaccess) are written from this code. A guard in the archive counts only when its bytes are exactly one the app writes.
 *
 *   php upload_guard.php sanitize <unpacked uploads dir> <guards.json>   removes what is not restored; prints "path<TAB>reason" per file left out
 *   php upload_guard.php guards <uploads dir> <guards.json>              writes the guard files
 */

/** The upload folders an install has (deploy/install.sh UPLOAD_SUBDIRS; a test keeps them equal). */
const RIVET_UPLOAD_FOLDERS = ['contracts', 'clients', 'custom', 'documents', 'document_templates', 'expenses', 'kb', 'recurring_tickets',
    'settings', 'training', 'users', 'tmp', 'tickets', 'ticket_templates'];

/** Folders whose files are only handed out by a PHP script: they (and their subfolders) carry a deny-all .htaccess (functions.php uploadFolderGuard). */
const RIVET_UPLOAD_PRIVATE = '#^(kb|training|task_attachments)/#';
const RIVET_UPLOAD_PRIVATE_HTACCESS = "# IT-DS-34: never served directly; files are delivered by a PHP script after an access check.\nRequire all denied\n";

/** index.php contents the app and this repository write. */
const RIVET_UPLOAD_INDEX_GUARDS = ['', "\n", "<?php\nhttp_response_code(403);\n"];

/** The .htaccess contents the app writes; uploads.htaccess is the one for uploads/ itself (a test keeps it equal to uploads/.htaccess). */
function rivetUploadHtaccessGuards(): array
{
    return [(string) file_get_contents(__DIR__ . '/uploads.htaccess'), RIVET_UPLOAD_PRIVATE_HTACCESS, "Require all denied\nOptions -Indexes -ExecCGI\n",
        "Require all denied\n"];
}

/** Extensions a web server may execute or parse. Looked for in EVERY dot-separated part of a name: "x.php.jpg" runs under some handler setups. */
const RIVET_UPLOAD_WEB_EXTENSIONS = '/^(php\d?|phtml|phtm|pht|phps|phar|shtml|shtm|stm|ctp|cgi|pl|asp|aspx|jsp)$/';

/** Why this file is not restored, or null. Script attachments the web server does not execute (.sh, .ps1, .bat, ...) are kept. */
function rivetUploadSkipReason(string $file, string $name): ?string
{
    $base = rtrim(strtolower(basename($name)), ". \t");   // trailing dots and spaces are dropped by some file systems and servers
    if (str_starts_with($base, '.ht') || in_array($base, ['.user.ini', '.env', 'web.config', 'apache.conf', 'apache2.conf', 'nginx.conf', 'index.php'], true)) {
        return 'server configuration or guard file';
    }
    $extensions = array_map('trim', explode('.', $base));
    array_shift($extensions);
    if (preg_grep(RIVET_UPLOAD_WEB_EXTENSIONS, $extensions)) {
        return 'file type that can run';
    }
    $size = (int) filesize($file);
    $data = (string) file_get_contents($file, false, null, 0, 4096) . ($size > 4096 ? (string) file_get_contents($file, false, null, max(4096, $size - 4096)) : '');
    // PHP's opening tags: "<?php", "<?=" and "<? ". XML prologs ("<?xml", "<?xpacket") are none of them. The short forms must be followed by
    // readable text, which the chance bytes of a picture or archive hardly ever are.
    if (stripos($data, '<?php') !== false || preg_match('/<\?(?:=|(?=\s))[\t\n\r\x20-\x7e]{3,}/', $data)) {
        return 'PHP code in the file';
    }
    // A program under a harmless name: only looked for where the name promises a picture or nothing.
    if (in_array((string) end($extensions), ['', 'jpg', 'jpeg', 'png', 'gif', 'webp'], true) && (str_starts_with($data, '#!') || str_starts_with($data, "\x7fELF"))) {
        return 'program content';
    }

    return null;
}

/**
 * Removes from $dir everything that is not restored.
 *
 * @return array{skipped: array<string,string>, guards: array<string,string>} files left out (path => reason); known guard files (path => content)
 */
function rivetUploadSanitize(string $dir): array
{
    $result = ['skipped' => [], 'guards' => []];
    $htaccess = rivetUploadHtaccessGuards();
    $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach (iterator_to_array($walk) as $item) {
        $path = $item->getPathname();
        $name = substr($path, strlen(rtrim($dir, '/')) + 1);
        if (!$item->isLink() && $item->isDir()) {
            continue;
        }
        if ($item->isLink() || !$item->isFile()) {
            $reason = 'link or special file';
        } else {
            $known = match (basename($name)) {
                'index.php' => RIVET_UPLOAD_INDEX_GUARDS,
                '.htaccess' => $htaccess,
                default => [],
            };
            $content = $known && $item->getSize() < 65536 ? (string) file_get_contents($path) : null;
            if ($content !== null && in_array($content, $known, true)) {
                $result['guards'][$name] = $content;
                unlink($path);
                continue;
            }
            $reason = rivetUploadSkipReason($path, $name);
        }
        if ($reason !== null) {
            $result['skipped'][preg_replace('/[^\x20-\x7e]/', '?', $name)] = $reason;
            if (!unlink($path)) {
                throw new RuntimeException("cannot remove $name from the unpacked uploads");
            }
        }
    }

    return $result;
}

/**
 * Writes the guard files: those the backup held in a known form; then uploads/.htaccess, the deny-all .htaccess of the private folders, and
 * an empty index.php (what deploy/install.sh makes) in uploads/, in every upload folder, existing or not, and in every other folder found there. A file or link already at such a
 * path is replaced.
 */
function rivetUploadWriteGuards(string $uploadDir, array $guards): void
{
    $uploadDir = rtrim($uploadDir, '/');
    $folders = array_merge([''], array_map(static fn (string $f): string => "$f/", RIVET_UPLOAD_FOLDERS));
    $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($uploadDir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($walk as $item) {
        if (!$item->isLink() && $item->isDir()) {
            $folders[] = substr($item->getPathname(), strlen($uploadDir) + 1) . '/';
        }
    }
    $guards += ['.htaccess' => rivetUploadHtaccessGuards()[0]];
    foreach ($folders as $folder) {
        $guards += [$folder . 'index.php' => ''];
        if (preg_match(RIVET_UPLOAD_PRIVATE, $folder)) {
            $guards += [$folder . '.htaccess' => RIVET_UPLOAD_PRIVATE_HTACCESS];
        }
    }
    foreach ($guards as $name => $content) {
        $target = "$uploadDir/$name";
        if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0750, true)) {
            throw new RuntimeException("cannot create the folder of $name");
        }
        if (is_link($target) || is_file($target)) {
            unlink($target);
        }
        if (file_put_contents($target, $content) === false) {
            throw new RuntimeException("cannot write the guard file $name");
        }
        chmod($target, 0640);
    }
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    try {
        if (($argv[1] ?? '') === 'sanitize' && isset($argv[3])) {
            $result = rivetUploadSanitize($argv[2]);
            if (file_put_contents($argv[3], json_encode((object) $result['guards'])) === false) {
                throw new RuntimeException('cannot write ' . $argv[3]);
            }
            foreach ($result['skipped'] as $name => $reason) {
                echo "$name\t$reason\n";
            }
            exit(0);
        }
        if (($argv[1] ?? '') === 'guards' && isset($argv[3])) {
            rivetUploadWriteGuards($argv[2], is_file($argv[3]) ? (array) json_decode((string) file_get_contents($argv[3]), true) : []);
            exit(0);
        }
        fwrite(STDERR, "usage: upload_guard.php sanitize|guards <dir> <guards.json>\n");
        exit(2);
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}
