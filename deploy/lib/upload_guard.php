<?php

declare(strict_types=1);

/*
 * RivetIT - what a restore puts back into uploads/. Used by deploy/restore*.sh and by the setup wizard, on an unpacked private copy.
 *
 * Decided by NAME only, never by content. A file whose name a web server could run or read as configuration is not put into uploads/: it is
 * moved, with its relative path, into a quarantine folder outside the web root and listed, so nothing is lost. uploads/' guard files
 * (index.php, .htaccess) are written by this code; a guard in the archive counts only when its bytes are exactly one the app writes.
 *
 *   php upload_guard.php sanitize <unpacked uploads dir> <guards.json> <quarantine dir>   prints "path<TAB>reason" per file left out
 *   php upload_guard.php guards <uploads dir> <guards.json>                              writes the guard files
 *   php upload_guard.php columns-query                                                   SQL: the columns that hold stored upload names
 *   php upload_guard.php records-query <quarantine dir>   (that result on stdin)         SQL: which record each quarantined file belongs to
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

/**
 * Why a file of this name is not put into uploads/, or null. The app stores uploads under random names with an allow-listed extension.
 * $browser (the setup wizard) also holds back scripts a web server could be set to run, and pages a browser would run that the app does not
 * accept as uploads.
 */
function rivetUploadSkipReason(string $name, bool $browser = false): ?string
{
    $base = rtrim(strtolower(basename($name)), ". \t");   // trailing dots and spaces are dropped by some file systems and servers
    if (str_starts_with($base, '.ht') || in_array($base, ['.user.ini', '.env', 'web.config', 'apache.conf', 'apache2.conf', 'nginx.conf', 'index.php'], true)) {
        return 'server configuration or guard file';
    }
    $extensions = array_map('trim', explode('.', $base));
    array_shift($extensions);
    if (preg_grep(RIVET_UPLOAD_WEB_EXTENSIONS, $extensions) || ($browser && preg_grep('/^(py|sh)$/', $extensions))) {
        return 'file type that can run';
    }
    if ($browser && $extensions && preg_match('/^(x?html?|mjs|js)$/', end($extensions))) {
        return 'web page the application does not accept';
    }

    return null;
}

/** A name as it can be shown or logged. */
function rivetUploadPrintable(string $name): string
{
    return (string) preg_replace('/[^\x20-\x7e]/', '?', $name);
}

/**
 * Takes out of $dir everything that does not go into uploads/: files into $quarantine (created when needed, private to this user), links are
 * removed.
 *
 * @return array{skipped: array<string,string>, guards: array<string,string>} files left out (path => reason); known guard files (path => content)
 */
function rivetUploadSanitize(string $dir, string $quarantine, bool $browser = false): array
{
    $result = ['skipped' => [], 'guards' => []];
    $htaccess = rivetUploadHtaccessGuards();
    $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    $items = iterator_to_array($walk);
    // A folder cannot carry the name of a file the server keeps in upload folders: the restore could not be finished.
    foreach ($items as $item) {
        $folder = rtrim(strtolower($item->getFilename()), ". \t");
        if (!$item->isLink() && $item->isDir() && in_array($folder, ['.htaccess', '.user.ini', 'index.php'], true)) {
            throw new RuntimeException('a folder in the backup\'s uploads is named like a file the server keeps: '
                . rivetUploadPrintable(substr($item->getPathname(), strlen(rtrim($dir, '/')) + 1)));
        }
    }
    foreach ($items as $item) {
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
            $reason = rivetUploadSkipReason($name, $browser);
        }
        if ($reason !== null) {
            if (!$item->isLink() && $item->isFile()) {
                $to = rtrim($quarantine, '/') . '/' . $name;
                $mask = umask(0077);
                $ok = (is_dir(dirname($to)) || mkdir(dirname($to), 0700, true)) && copy($path, $to) && chmod($to, 0600);
                umask($mask);
                if (!$ok) {
                    throw new RuntimeException("cannot move $name into the quarantine folder $quarantine");
                }
            }
            $result['skipped'][rivetUploadPrintable($name)] = $reason;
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
 * path is replaced, except a guard that is already there (the files of a git checkout stay as they are).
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
        if (is_file($target) && !is_link($target)) {
            $there = (string) file_get_contents($target);
            if ($there === $content || (basename($name) === 'index.php' && in_array($there, RIVET_UPLOAD_INDEX_GUARDS, true))) {
                continue;
            }
        }
        // Written beside it and renamed over it: the guard is never missing, and a failed write leaves what was there.
        $new = dirname($target) . '/.ht-new-' . bin2hex(random_bytes(6));
        if (file_put_contents($new, $content) !== strlen($content) || !chmod($new, 0640) || !rename($new, $target)) {
            if (is_file($new)) {
                unlink($new);
            }
            throw new RuntimeException("cannot write the guard file $name");
        }
    }
}

/** Lists (table, column, primary key) of every column that holds the stored name of an upload. */
function rivetUploadColumnsQuery(): string
{
    return "SELECT c.TABLE_NAME, c.COLUMN_NAME, k.COLUMN_NAME FROM information_schema.COLUMNS c JOIN information_schema.KEY_COLUMN_USAGE k"
        . " ON k.TABLE_SCHEMA = c.TABLE_SCHEMA AND k.TABLE_NAME = c.TABLE_NAME AND k.CONSTRAINT_NAME = 'PRIMARY' AND k.ORDINAL_POSITION = 1"
        . " WHERE c.TABLE_SCHEMA = DATABASE() AND c.COLUMN_NAME LIKE '%reference\\_name'";
}

/**
 * The query saying which record each quarantined file belongs to ('' when there is nothing to ask).
 *
 * @param list<array<int,string>> $columns rows of rivetUploadColumnsQuery()
 */
function rivetUploadRecordsQuery(string $quarantine, array $columns): string
{
    $names = [];
    if (is_dir($quarantine)) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($quarantine, FilesystemIterator::SKIP_DOTS)) as $file) {
            $names[$file->getFilename()] = "X'" . bin2hex($file->getFilename()) . "'";   // hex literals: nothing from the archive is SQL text
        }
    }
    $parts = [];
    foreach ($columns as [$table, $column, $key]) {
        if ($names && preg_match('/^\w+$/', $table . $column . $key)) {
            $parts[] = "SELECT `$column`, CONCAT('$table.$key=', `$key`) FROM `$table` WHERE `$column` IN (" . implode(',', $names) . ')';
        }
    }

    return implode(' UNION ALL ', $parts);
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    try {
        if (($argv[1] ?? '') === 'columns-query') {
            echo rivetUploadColumnsQuery(), ";\n";
            exit(0);
        }
        if (($argv[1] ?? '') === 'records-query' && isset($argv[2])) {
            $rows = array_filter(array_map(static fn (string $l): array => explode("\t", $l), explode("\n", trim((string) stream_get_contents(STDIN)))),
                static fn (array $r): bool => count($r) === 3);
            $sql = rivetUploadRecordsQuery($argv[2], $rows);
            echo $sql === '' ? 'DO 0' : $sql, ";\n";
            exit(0);
        }
        if (($argv[1] ?? '') === 'sanitize' && isset($argv[4])) {
            $result = rivetUploadSanitize($argv[2], $argv[4]);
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
        fwrite(STDERR, "usage: upload_guard.php sanitize|guards|columns-query|records-query (see the file header)\n");
        exit(2);
    } catch (Throwable $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
}
