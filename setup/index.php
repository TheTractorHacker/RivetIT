<?php

if (file_exists("../config.php")) {
    include "../config.php";

}

include "../functions.php"; // Global Functions

/**
 * IT-RT3: config.php was just appended to ($config_enable_setup = 0). A PHP-FPM pool keeps a cached (opcache) copy and the CLI has its own cache, so the very
 * next request could still run the old file and show the wizard (or the "finished" 403) again. Drop the stat cache and this process's cached copy.
 */
function setupConfigChanged(string $path): void
{
    clearstatcache(true);
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($path, true);
    }
}
include "../includes/database_version.php";
require_once __DIR__ . "/../includes/setup_guard.php";
// The wizard needs a real session for its CSRF token and the first-user marker (it had none before: its flash messages were lost).
// A fresh install has no database yet, so session_init.php runs with $mysqli unset.
require_once __DIR__ . "/../includes/session_init.php";

$setup_flag_was_unset = !isset($config_enable_setup);
if ($setup_flag_was_unset) {
    $config_enable_setup = 1;
}

if ($config_enable_setup == 0) {
    header("Location: /login.php");
    exit;
}

// IT-RT-IT-DELTA-11: an install with no explicit flag (an install left mid-wizard, or one whose config.php never got the final-step line) that already
// has staff users is a finished one: only the session that just created the first user may continue the wizard (company / localisation / final step).
if ($setup_flag_was_unset && isset($mysqli) && $mysqli instanceof mysqli && empty($_SESSION['setup_user_created']) && setupInstallHasUsers($mysqli)) {
    // (not a redirect to /login.php: login.php sends an install without the flag to /setup, which would loop)
    http_response_code(403);
    // IT-RT2: say the truth on an install whose wizard never finished (no company row: the installing session was lost after the first user)
    $setup_has_company = false;
    if ($r_co = @mysqli_query($mysqli, 'SELECT 1 FROM companies LIMIT 1')) { $setup_has_company = mysqli_num_rows($r_co) > 0; }
    if (!$setup_has_company) {
        exit('Setup was started on this installation (a user exists) but not finished: the company step is missing, and only the browser session that created the first user can continue it. '
            . 'To start over, delete the user from the database and reload this page, or finish from the command line (scripts/setup_cli.php), then run the database update. '
            . 'Do not add  $config_enable_setup = 0;  to config.php until the company exists.');
    }
    exit('Setup is finished for this installation. If you have just completed it, wait a few seconds and open the login page (a cached copy of config.php can lag behind for a moment). '
        . 'To close this page for good, add  $config_enable_setup = 0;  to config.php.');
}

// Every setup POST needs the wizard's own CSRF token (there is no login to hang one on yet). IT-DS-151
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && !setupCsrfValid($_POST['setup_csrf'] ?? null)) {
    http_response_code(403);
    exit('Invalid or missing setup token. Reload the setup page and try again.');
}

$mysqli_available = isset($mysqli) && $mysqli instanceof mysqli;
$can_show_restore = false;
$should_skip_to_user = false;

if (file_exists("../config.php") && $mysqli_available) {
    $table_result = mysqli_query($mysqli, "SHOW TABLES LIKE 'users'");
    if ($table_result && mysqli_num_rows($table_result) > 0) {
        $can_show_restore = true;
        $should_skip_to_user = true;
    } else {
        // If DB exists but doesn't have user table yet, maybe still allow restore
        $all_tables = mysqli_query($mysqli, "SHOW TABLES");
        if ($all_tables && mysqli_num_rows($all_tables) > 0) {
            $can_show_restore = true;
        }
    }
}

include_once "../includes/settings_localization_array.php";
$errorLog = ini_get('error_log') ?: "Debian/Ubuntu default is usually /var/log/apache2/error.log";

// Get a list of all available timezones
$timezones = DateTimeZone::listIdentifiers();

if (isset($_POST['add_database'])) {

    // Check if database has been set up already. If it has, direct user to edit directly instead.
    if (file_exists('../config.php')) {
        $_SESSION['alert_message'] = "Database already configured. Any further changes should be made by editing the config.php file.";
        header("Location: ?user");
        exit;
    }

    $host = trim((string) ($_POST['host'] ?? ''));
    $database = trim((string) ($_POST['database'] ?? ''));
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = trim((string) ($_POST['password'] ?? ''));
    $config_base_url = (string) $_SERVER['HTTP_HOST'];
    if (!preg_match('/^(\[[0-9A-Fa-f:]+\]|[A-Za-z0-9.\-]+)(:[0-9]{1,5})?$/', $config_base_url)) {
        die('Invalid host name in the request.');
    }

    $installation_id = randomString(32);

    // Per-installation key for encryptSetting()/decryptSetting() - see below.
    $settings_enc_key = bin2hex(random_bytes(32));

    // Ensure variables meet specific criteria (very basic examples)
    if (!preg_match('/^[a-zA-Z0-9.-]+$/', $host)) {
        die('Invalid host format.');
    }

    // IT-RT3: a new install never silently adopts a key file that already exists (the host's live key ring): the operator ticks a box to say so.
    require_once __DIR__ . '/../includes/setup_keyfile_guard.php';
    if (rivetSetupKeyfileGuard($database, (string) (getenv('RIVETIT_KEYFILE') ?: ''), isset($_POST['use_existing_keyfile'])) !== null) {
        $kf_existing = (string) (getenv('RIVETIT_KEYFILE') ?: '/etc/rivetit/keys.json');
        $_SESSION['alert_message'] = "A key file already exists at $kf_existing. This install would encrypt its settings under that existing key ring. Tick \"Use the existing key file\" below to do that on purpose, or set RIVETIT_KEYFILE to a file of its own for this instance.";
        header("Location: ?database");
        exit;
    }

    // Test database connection before writing it to config.php

    $conn = mysqli_connect($host, $username, $password, $database);
    if (!$conn) {
        exit("<b>Database connection failed - please check and try again</b> <br> <br>" . mysqli_connect_error());
    }
    // before config.php or a table is written
    require_once __DIR__ . '/../includes/db_engine.php';
    if (($engine_problem = dbEngineProblem($conn)) !== '') {
        exit('<b>' . nl2br(htmlspecialchars($engine_problem, ENT_QUOTES)) . '</b>');
    }

    // db.sql replaces same-named tables: only into an empty database, or one this setup already started on.
    require_once __DIR__ . '/../deploy/lib/restore_guard.php';
    if (!rivetDatabaseIsOwnOrEmpty($conn, $installation_id)) {
        die("The database holds data that is not this installation's, so setup will not write into it. Use an empty database.");
    }
    rivetDatabaseSetMark($conn, RIVET_DATABASE_SETUP_MARK);

    $new_config = "<?php\n\n";
    $new_config .= "\$dbhost = " . var_export($host, true) . ";\n";
    $new_config .= "\$dbusername = " . var_export($username, true) . ";\n";
    $new_config .= "\$dbpassword = " . var_export($password, true) . ";\n";
    $new_config .= "\$database = " . var_export($database, true) . ";\n";
    $new_config .= "\$mysqli = mysqli_connect(\$dbhost, \$dbusername, \$dbpassword, \$database) or die('Database Connection Failed');\n";
    // Empty = the product name (APP_NAME, includes/branding.php) at runtime: appDisplayName() in functions.php.
    // Writing the name itself would pin it, so a later rename or RIVETIT_APP_NAME would not reach the e-mails.
    $new_config .= "\$config_app_name = ''; // empty: use the product name (APP_NAME)\n";
    $new_config .= "\$config_base_url = " . var_export($config_base_url, true) . ";\n";
    $new_config .= "\$config_https_only = TRUE;\n";
    $new_config .= "\$repo_branch = 'master';\n";
    $new_config .= "\$installation_id = '$installation_id';\n";
    // Per-installation key for encryptSetting()/decryptSetting() - SMTP and IMAP
    // passwords, OAuth refresh tokens, RMM/UniFi API keys, webhook secrets and the
    // canonical credential-vault master key are all wrapped with it. It MUST be
    // generated here: encryptSetting() now refuses to write a secret without one,
    // and before this line existed no code path ever created it, so every install
    // silently stored those columns in cleartext.
    $new_config .= "\$config_settings_enc_key = '$settings_enc_key';\n";

    if (file_put_contents("../config.php", $new_config) !== false && file_exists('../config.php')) {

        // PHP may still hold an earlier config.php: what is read here must be the file just written, or the database is marked for another install.
        setupConfigChanged(realpath("../config.php") ?: "../config.php");
        include "../config.php";

        // The key file (RivetCore\Crypto, docs/KEY_MANAGEMENT.md): a new install starts on it. The config.php key above becomes kid k1, so
        // everything derived from it stays valid. If this process cannot write it (it usually cannot create /etc/rivetit) the install carries
        // on with the config.php key and the message says how to create the file.
        require_once __DIR__ . '/../vendor/autoload.php';
        $key_file_result = \ITFlow\Crypto\KeyAdmin::createForInstall($settings_enc_key);


        // Name of the file
        $filename = '../db.sql';
        // Temporary variable, used to store current query
        $templine = '';
        // Read in entire file
        $lines = file($filename);
        // Loop through each line
        foreach ($lines as $line) {
            // Skip it if it's a comment
            if (substr($line, 0, 2) == '--' || $line == '')
                continue;

            // Add this line to the current segment
            $templine .= $line;
            // If it has a semicolon at the end, it's the end of the query
            if (substr(trim($line), -1, 1) == ';') {
                // Perform the query
                mysqli_query($mysqli, $templine);
                // Reset temp variable to empty
                $templine = '';
            }
        }

        rivetDatabaseSetMark($mysqli, rivetDatabaseMark($installation_id, (string) $database));

        $_SESSION['alert_message'] = "Database successfully added, now lets add a user." . (($key_file_result['status'] ?? '') === 'failed' ? " Note: " . $key_file_result['message'] : '');
        header("Location: ?user");
        exit;

    } else {
        // There was an error writing the file
        // Display an error message and redirect to the setup page
        $_SESSION['alert_message'] = "Did not successfully write the config.php file to the filesystem, Please Input the database information again.";
        header("Location: ?database");
        exit;
    }

}

if (isset($_POST['restore'])) {

    // An install that already has users is a finished (or taken-over) install: never wipe it from this unauthenticated page.
    // A restore into an empty database is the legitimate first-boot case. (IT-DS-151)
    if (setupInstallHasUsers($mysqli ?? null)) {
        http_response_code(403);
        exit('Users already exist in this database, so setup will not restore over it. Restore with deploy/restore_admin_zip.sh instead, or clear the users first.');
    }

    // ---------- Long-running guards ----------
    @set_time_limit(0);
    if (function_exists('ini_set')) { @ini_set('memory_limit', '1024M'); }

    // Hardened zip-restore validation helpers (safeExtractZip, hasDangerousExtension,
    // contentLooksExecutable, extractUploadsZipWithValidationReport) - used below to
    // validate uploads.zip (extension + content type + boundary), not just zip-slip.
    require_once __DIR__ . '/setup_functions.php';

    // ---------- Minimal helpers (scoped) ----------
    if (!function_exists('deleteDir')) {
        function deleteDir($dir) {
            if (!is_dir($dir)) return;
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $item) {
                $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
            }
            @rmdir($dir);
        }
    }

    // ---------- 1) Validate uploaded backup ----------
    if (!isset($_FILES['backup_zip']) || $_FILES['backup_zip']['error'] !== UPLOAD_ERR_OK) {
        die("No backup file uploaded or upload failed.");
    }

    $file = $_FILES['backup_zip'];
    $fileExt = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if ($fileExt !== "zip") {
        die("Only .zip files are allowed.");
    }

    // ---------- 2) Save to secure temp ----------
    $tempZip = tempnam(sys_get_temp_dir(), "restore_");
    if (!move_uploaded_file($file["tmp_name"], $tempZip)) {
        die("Failed to save uploaded backup file.");
    }
    @chmod($tempZip, 0600);

    $zip = new ZipArchive;
    if ($zip->open($tempZip) !== TRUE) {
        @unlink($tempZip);
        die("Failed to open backup zip file.");
    }

    // ---------- 3) Guard & extract OUTER zip ----------
    $tempDir = sys_get_temp_dir() . "/restore_temp_" . uniqid("", true);
    if (!mkdir($tempDir, 0700, true)) {
        $zip->close();
        @unlink($tempZip);
        die("Failed to create temp directory.");
    }

    // IT-RT10: whatever ends this request (a fatal, an out-of-memory) must not leave the extracted files in the shared temp dir
    register_shutdown_function(static function () use ($tempDir, $tempZip): void { deleteDir($tempDir); @unlink($tempZip); });   // IT-RT11: the uploaded copy too
    $budget = setupZipBudgetReason($zip, (int) @filesize($tempZip), sys_get_temp_dir());
    if ($budget !== null) {
        $zip->close();
        @unlink($tempZip);
        deleteDir($tempDir);
        die('The backup was refused: ' . $budget . '.');
    }

    // Zip-slip guard (outer)
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if ($name === false) continue;
        if (strpos($name, '..') !== false || preg_match('#^(?:/|\\\\|[a-zA-Z]:[\\\\/])#', $name)) {
            $zip->close();
            @unlink($tempZip);
            deleteDir($tempDir);
            die("Invalid file path in outer ZIP.");
        }
    }

    // IT-RT11: stream ONLY the entries the restore reads (db.sql, uploads.zip, version.txt, the manifest) and count the bytes really written: the sizes the
    // zip declares (checked above, as an early refusal) are attacker-controlled, so extractTo() could still write a 1000:1 expansion. The budget is shared
    // with the uploads.zip staging below and reserved across concurrent requests.
    $tempFilesize = (int) @filesize($tempZip);
    $diskBudget = new SetupDiskBudget(sys_get_temp_dir(), min(6 * 1024 * 1024 * 1024, 64 * $tempFilesize + 64 * 1024 * 1024));
    register_shutdown_function(static function () use ($diskBudget): void { $diskBudget->release(); });
    $hasPostgresStore = $zip->locateName('rmm-postgres.dump') !== false;
    $extractWhy = setupExtractOuterZip($zip, $tempDir, $tempFilesize, $diskBudget);
    if ($extractWhy !== null) {
        $zip->close();
        @unlink($tempZip);
        deleteDir($tempDir);
        $diskBudget->release();
        error_log('RivetIT setup restore refused while unpacking: ' . $extractWhy);
        die('The backup was refused: ' . htmlspecialchars($extractWhy, ENT_QUOTES, 'UTF-8') . '.');
    }

    $zip->close();
    @unlink($tempZip);

    if (!is_file("$tempDir/db.sql")) {
        deleteDir($tempDir);
        die("Missing db.sql in the backup archive.");
    }

    // The backup passphrase opens the manifest (the settings key). Checked before anything changes: without it the restore would succeed
    // with every saved secret unreadable, so going on is an explicit choice.
    if (is_file("$tempDir/backup-manifest.json.enc") && empty($_POST['restore_without_settings_key'])
        && !setupManifestOpens("$tempDir/backup-manifest.json.enc", trim((string) ($_POST['backup_passphrase'] ?? '')))) {
        deleteDir($tempDir);
        die("Nothing was restored: the backup passphrase is missing or wrong (it does not open this backup's manifest). Enter the passphrase that was set when the backup was taken. Only if it is lost, tick \"Restore without the settings key\" on the restore page.");
    }

    // Is this backup's database version one this code supports? Checked, like the passphrase above, before uploads.zip is unpacked
    // (files left out of it go to the quarantine folder) and before the database is touched.
    require_once __DIR__ . '/../vendor/autoload.php';
    $versionGate = setupBackupVersionGate("$tempDir/db.sql", dirname(__DIR__), !empty($_POST['restore_even_if_version_unknown']));
    if ($versionGate['refusal'] !== '') {
        deleteDir($tempDir);
        die(htmlspecialchars($versionGate['refusal'], ENT_QUOTES, 'UTF-8'));
    }

    // ---------- 3b) Validate uploads.zip into a staging directory BEFORE touching the database or uploads/ (IT-DS-152) ----------
    // Files the web server could execute and unknown guard files are left out and reported (script attachments such as .ps1/.bat/.sh
    // are kept); a failure here leaves the existing install untouched.
    $uploadsZipPath = "$tempDir/uploads.zip";
    if (!file_exists($uploadsZipPath)) {
        deleteDir($tempDir);
        die("Missing uploads.zip in the backup archive.");
    }
    $stageZip = new ZipArchive;
    if ($stageZip->open($uploadsZipPath) !== TRUE) {
        deleteDir($tempDir);
        die("Failed to open uploads.zip in backup.");
    }
    $stageDir = "$tempDir/uploads_stage";
    $diskBudget->startPhase(min(6 * 1024 * 1024 * 1024, 64 * $tempFilesize + 64 * 1024 * 1024));   // IT-RT12: the staged contents get their own allowance (uploads were counted twice)
    $stageResult = extractUploadsZipWithValidationReport($stageZip, $stageDir, [
        'blocked_exts' => ['php','php3','php4','php5','php7','php8','phps','phtml','phar','cgi','pl','jsp','asp','aspx','htaccess','user.ini'],
        'budget' => $diskBudget, 'temp_dir' => $tempDir, 'max_entries' => 200000,   // IT-RT11: real-bytes budget, scratch files under $tempDir
        'content_scan' => false,   // IR30: ordinary text/script attachments must not block a restore
        'skip_runnable' => true,
        'browser_rules' => true,
        'max_file_bytes' => 500 * 1024 * 1024,   // what the application accepts as one upload
        'quarantine' => "$tempDir/quarantine",   // kept for good only once the restore has gone through
    ]);
    $stageZip->close();
    if (!$stageResult['ok']) {
        deleteDir($tempDir);
        $reasons = array_map(function ($issue) {
            return htmlspecialchars($issue['path'], ENT_QUOTES, 'UTF-8') . ': ' . htmlspecialchars($issue['reason'], ENT_QUOTES, 'UTF-8');
        }, $stageResult['issues'] ?? []);
        die("uploads.zip failed validation; nothing was changed:<br>" . implode("<br>", array_slice($reasons, 0, 25)));
    }

    // Everything that could stop the files from being put back is settled here, before anything is changed. Files of a type that is not restored
    // are left out only when the operator says so; .htaccess and .user.ini of the backup are never written and do not ask.
    $held = array_filter($stageResult['skipped'], static fn (string $why, string $path): bool => $why !== 'server configuration or guard file' || basename($path) === 'index.php', ARRAY_FILTER_USE_BOTH);
    if ($held && empty($_POST['skip_blocked_files'])) {
        deleteDir($tempDir);
        $lines = [];
        foreach ($held as $path => $why) {
            $lines[] = htmlspecialchars("$path: $why", ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        }
        die("Nothing was restored: these files of the backup are of a type that is not restored:<br>" . implode("<br>", $lines)
            . "<br><br>To restore everything else, go back, tick \"Restore without these files\" and send the backup again. They stay in the backup zip.");
    }
    $uploadDir = rtrim(__DIR__ . "/../uploads", '/\\') . '/';
    $stagedFiles = iterator_count(new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stageDir, FilesystemIterator::SKIP_DOTS)));
    $problem = !$stagedFiles && !$stageResult['guards'] ? 'uploads.zip holds no files to restore' : setupUploadsTargetProblem($uploadDir, $stageDir);
    if ($problem !== null) {
        deleteDir($tempDir);
        die("Nothing was restored: " . htmlspecialchars($problem, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . ".");
    }

    // The backup passphrase opens the manifest (the settings key). Checked before anything changes: without it the restore would succeed
    // with every saved secret unreadable, so going on is an explicit choice.
    if (is_file("$tempDir/backup-manifest.json.enc") && empty($_POST['restore_without_settings_key'])
        && !setupManifestOpens("$tempDir/backup-manifest.json.enc", trim((string) ($_POST['backup_passphrase'] ?? '')))) {
        deleteDir($tempDir);
        die("Nothing was restored: the backup passphrase is missing or wrong (it does not open this backup's manifest). Enter the passphrase that was set when the backup was taken. Only if it is lost, tick \"Restore without the settings key\" on the restore page.");
    }

    // The browser cannot load the PostgreSQL store of the device history: leaving it out is an explicit choice, never silent.
    if ($hasPostgresStore && empty($_POST['restore_without_rmm_history'])) {
        deleteDir($tempDir);
        die("Nothing was restored: this backup holds the device history in PostgreSQL, which this page cannot restore. Restore it with deploy/restore_admin_zip.sh, or tick \"Restore without the device history\" on the restore page.");
    }

    // Before anything is dropped: the database must be this installation's own, or empty, or named by the operator.
    require_once __DIR__ . '/../deploy/lib/restore_guard.php';
    if (rivetDatabaseIsSystem((string) ($database ?? ''))) {
        deleteDir($tempDir);
        die('Nothing was restored: config.php names a database of the server itself, which is never a restore target.');
    }
    if (!rivetDatabaseIsOwnOrEmpty($mysqli, (string) ($installation_id ?? ''))
        && (string) ($_POST['confirm_database'] ?? '') !== (string) ($database ?? '')) {
        deleteDir($tempDir);
        $others = rivetDatabaseUnknownTables($mysqli);
        if ($others) {
            die("Nothing was restored: the database also holds tables that are not this application's, such as: " . htmlspecialchars(implode(', ', array_slice($others, 0, 3)), ENT_QUOTES, 'UTF-8') . ". A restore deletes everything in the database. To go on anyway, type its name in the \"Database name\" field of the restore page.");
        }
        die("Nothing was restored: the database holds data and is not marked as this installation's own, and a restore deletes all of it. If it really is this installation's database, type its name in the \"Database name\" field of the restore page.");
    }

    // ---------- 4) Restore SQL (via PHP, no CLI) ----------
    $sqlPath = "$tempDir/db.sql";
    if (file_exists($sqlPath)) {
        // IT-RT8: BEFORE anything is dropped: the account must be confined to the application schema and the dump must pass the exact-allowlist filter
        // (the same gates as deploy/restore_admin_zip.sh and the restore drill); a refusal leaves the install untouched
        $restoreCtx = null;
        try {
            $inventory = setupPrepareDump($sqlPath);
            $restoreCtx = setupCheckRestoreSql($mysqli, $sqlPath);
        } catch (Throwable $e) {
            deleteDir($tempDir);
            // IT-RT9: this page is open to any visitor while no user exists: the reason (schema names, grant text, text from the server) goes to the log, not the page
            error_log('RivetIT setup restore refused: ' . $e->getMessage());
            $shown = $e instanceof SetupRestoreRefused ? $e->publicMessage() : 'the database could not be checked before the restore';
            die("Restore refused; nothing was changed: " . htmlspecialchars($shown, ENT_QUOTES, 'UTF-8'));
        }
        // Drop-all first (foreign key safe). SHOW TABLES lists views too, but
        // `DROP TABLE IF EXISTS` on a VIEW's name is a silent no-op in
        // MySQL/MariaDB - a leftover view on the TARGET that isn't in the
        // backup being restored would otherwise silently survive this
        // "restore" (not a true 1:1 result). db.sql now also carries stored
        // routines (see dump_database_streaming()'s routine-capture block in
        // admin/post/backup.php), which SHOW TABLES never lists at all, so
        // those need their own drop too. Matches
        // deploy/restore_admin_zip.sh's import_database() - the CLI
        // counterpart to this exact same admin-zip restore format - so both
        // restore paths for this backup format give the same true 1:1
        // result instead of this older browser path silently falling short.
        mysqli_query($mysqli, "SET FOREIGN_KEY_CHECKS = 0");
        $dbNameRow = mysqli_fetch_assoc(mysqli_query($mysqli, "SELECT DATABASE() AS db"));
        $dbName = $dbNameRow['db'] ?? '';
        if ($dbName !== '') {
            $dropStmt = mysqli_prepare(
                $mysqli,
                "SELECT CONCAT('DROP ', IF(table_type='VIEW','VIEW','TABLE'), ' IF EXISTS `', table_name, '`;') FROM information_schema.tables WHERE table_schema = ?
                 UNION ALL
                 SELECT CONCAT('DROP ', routine_type, ' IF EXISTS `', routine_name, '`;') FROM information_schema.routines WHERE routine_schema = ?"
            );
            if ($dropStmt) {
                mysqli_stmt_bind_param($dropStmt, 'ss', $dbName, $dbName);
                mysqli_stmt_execute($dropStmt);
                $dropResult = mysqli_stmt_get_result($dropStmt);
                if ($dropResult) {
                    while ($dropRow = mysqli_fetch_row($dropResult)) {
                        mysqli_query($mysqli, $dropRow[0]);
                    }
                }
                mysqli_stmt_close($dropStmt);
            }
        }
        mysqli_query($mysqli, "SET FOREIGN_KEY_CHECKS = 1");
        if (!empty($installation_id)) {
            rivetDatabaseSetMark($mysqli, rivetDatabaseMark((string) $installation_id, (string) $database));
        }

        try {
            importSqlFile($mysqli, $sqlPath, $restoreCtx);
        } catch (Throwable $e) {
            deleteDir($tempDir);
            error_log('RivetIT setup restore import failed: ' . $e->getMessage());
            die("SQL import failed; the reason is in the server's error log.");
        }
        $problems = setupRestoreProblems($mysqli, $inventory, "$tempDir/table-snapshot.json");
        if ($problems) {
            deleteDir($tempDir);
            error_log('RivetIT setup restore incomplete: ' . implode(', ', $problems));
            die("Restore incomplete: the database is missing part of what the backup lists (see the server's error log). Drop and recreate the database, then run the restore again.");
        }
    } else {
        deleteDir($tempDir);
        die("Missing db.sql in the backup archive.");
    }

    // ---------- 5) (before the uploads, so the site works whatever happens to them) Recover settings_enc_key from the backup's manifest ----------
    // See applyManifestSettingsEncKey()'s own doc comment (setup_functions.php) for why this
    // matters: without it, a restore onto any config.php other than this backup's own original
    // one leaves every encrypted settings column (SMTP/IMAP passwords, RMM/webhook secrets, the
    // wrapped credential-vault master key) permanently undecryptable, silently.
    $configPath = __DIR__ . '/../config.php';
    $manifestResult = applyManifestSettingsEncKey(
        $tempDir,
        trim($_POST['backup_passphrase'] ?? '') !== '' ? trim($_POST['backup_passphrase']) : null,
        $configPath,
        trim($_POST['settings_enc_key'] ?? '') !== '' ? trim($_POST['settings_enc_key']) : null
    );

    // ---------- 6) Optional: version info ----------
    $versionTxt = "$tempDir/version.txt";
    if (file_exists($versionTxt)) {
        $versionInfo = @file_get_contents($versionTxt);
        if ($versionInfo !== false) {
            logAction("Backup Restore", "Version Info", $versionInfo);
        }
    }

    // ---------- Finalize setup flag (append safely) ----------
    $append = "\n\$config_enable_setup = 0;\n\n";
    $flagSet = (bool) @file_put_contents($configPath, $append, FILE_APPEND | LOCK_EX);
    if ($flagSet) {
        setupConfigChanged($configPath);
    }
    // ---------- 6) Restore uploads directory ----------
    $uploadsZip = "$tempDir/uploads.zip";

    if (!file_exists($uploadsZip)) {
        deleteDir($tempDir);
        die("Missing uploads.zip in the backup archive.");
    }

    $notRestored = setupPublishUploads($stageDir, $uploadDir, $stageResult['guards']);

    $fileCount = 0; $dirCount = 0;
    if (is_dir($uploadDir)) {
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($uploadDir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST,
            RecursiveIteratorIterator::CATCH_GET_CHILD
        );
        foreach ($it as $node) {
            if ($node->isDir()) $dirCount++;
            else $fileCount++;
        }
    }
    $_SESSION['alert_message'] = ($notRestored ? "The database was restored, but not all files were ($fileCount files, $dirCount folders in uploads)."
        : "Full backup restored successfully ($fileCount files, $dirCount folders).")
        . ($flagSet ? '' : " The setup flag could not be updated: please set \$config_enable_setup = 0 in config.php.");

    $keptIn = setupQuarantineDir();
    try {
        setupPublishQuarantine("$tempDir/quarantine", $keptIn);
        $_SESSION['alert_message'] .= htmlspecialchars(setupQuarantineReport($mysqli, $stageResult['skipped'], $keptIn), ENT_QUOTES, 'UTF-8');
    } catch (Throwable $e) {
        error_log('Restore: ' . $e->getMessage());
        $_SESSION['alert_message'] .= ' Some files were not put back into uploads and could not be kept either; they are still in the backup.';
    }
    deleteDir($tempDir);
    // Manifest outcome is appended as its own sentence regardless of which branch above ran,
    // so a browser restore that recovers (or fails to recover) settings_enc_key is exactly as
    // visible as one that succeeds/fails the setup-flag write.
    $_SESSION['alert_message'] .= ' ' . $manifestResult['message'];

    // ---------- 9) Done ----------
    if ($stageResult['skipped'] || $notRestored || $versionGate['warning'] !== '') {
        // Said here, on a page of its own: the sign-in page shows no message.
        $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = $notRestored ? 'Database restored, some files were not' : 'Backup restored';
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>' . $h($title) . '</title></head><body><h1>' . $h($title) . '</h1><p>'
            . $h(htmlspecialchars_decode($_SESSION['alert_message'], ENT_QUOTES)) . '</p>';
        if ($versionGate['warning'] !== '') {
            echo '<p><strong>' . $h($versionGate['warning']) . '</strong></p>';
        }
        if ($notRestored) {
            echo '<h2>The database was restored, these files were not:</h2><ul>';
            foreach (array_slice($notRestored, 0, 50) as $path) {
                echo '<li>' . $h($path) . '</li>';
            }
            echo (count($notRestored) > 50 ? '<li>' . $h('and ' . (count($notRestored) - 50) . ' more') . '</li>' : '') . '</ul>';
            echo setupFinishRestoreHtml(dirname(__DIR__));
        }
        if ($stageResult['skipped']) {
            echo '<h2>Not put back into uploads</h2><ul>';
            foreach ($stageResult['skipped'] as $path => $why) {
                echo '<li>' . $h("$path: $why") . '</li>';
            }
            echo '</ul>';
        }
        echo '<p><a href="../login.php">Continue to sign in</a></p></body></html>';
        exit;
    }
    header("Location: ../login.php");
    exit;
}

if (isset($_POST['add_user'])) {
    // mysqli_num_rows() on a SELECT COUNT(*) result is always 1 (one aggregate row is
    // always returned, however many users exist) - this guard never actually fired.
    // Fetch the real count instead, and treat this as the primary gate against creating
    // a second admin on an already-populated instance, independent of config_enable_setup
    // (which some deployments never get around to flipping off after install).
    $user_count = intval(mysqli_fetch_row(mysqli_query($mysqli, "SELECT COUNT(*) FROM users"))[0]);
    if ($user_count > 0) {
        $_SESSION['alert_message'] = "Users already exist in the database. Clear them to reconfigure here.";
        header("Location: ?company");
        exit;
    }

    $name = sanitizeInput($_POST['name']);
    $email = sanitizeInput($_POST['email']);

    // Staff password policy (includes/security_policy.php): 12+ characters, not the name or email address.
    require_once __DIR__ . '/../includes/security_policy.php';
    $pw_error = secPasswordPolicyError(trim((string) ($_POST['password'] ?? '')), ['name' => trim((string) ($_POST['name'] ?? '')), 'email' => trim((string) ($_POST['email'] ?? '')), 'username' => trim((string) ($_POST['email'] ?? ''))]);
    if ($pw_error !== null) {
        $_SESSION['alert_message'] = $pw_error;
        header("Location: ?user");
        exit;
    }
    $password = secPasswordHash(trim($_POST['password']));

    //Generate master encryption key
    $site_encryption_master_key = randomString();

    //Generate user specific key
    $user_specific_encryption_ciphertext = setupFirstUserSpecificKey(trim($_POST['password']), $site_encryption_master_key);

    mysqli_query($mysqli,"INSERT INTO users SET user_name = '$name', user_email = '$email', user_password = '$password', user_specific_encryption_ciphertext = '$user_specific_encryption_ciphertext', user_role_id = 3");
    // db.sql carries the AUTO_INCREMENT counter of the database it was dumped from, so the first user is not necessarily id 1.
    // Everything below that used a hard-coded 1 (avatar folder, avatar row, settings row) now uses the real id.
    $first_user_id = intval(mysqli_insert_id($mysqli));

    // Persist the canonical copy now, while the freshly-minted master key is
    // still in scope - the ?company step (a separate request) has no way to
    // recover it otherwise. Must happen here, not later.
    setCanonicalVaultKey($mysqli, $site_encryption_master_key);

    session_regenerate_id(true);   // IT-RT2: the marker below must not ride on a session id the visitor chose earlier
    $_SESSION['setup_user_created'] = true;   // company / localisation steps are only for the session that created the first user (IT-DS-151)

    mkdirMissing("../uploads/users/$first_user_id");

    //Check to see if a file is attached
    if ($_FILES['file']['tmp_name'] != '') {

        // get details of the uploaded file
        $file_error = 0;
        $file_tmp_path = $_FILES['file']['tmp_name'];
        $file_name = $_FILES['file']['name'];
        $file_size = $_FILES['file']['size'];
        $file_type = $_FILES['file']['type'];
        $file_name_parts = explode('.', $_FILES['file']['name']);
        $file_extension = strtolower(end($file_name_parts));

        // sanitize file-name
        $new_file_name = md5(time() . $file_name) . '.' . $file_extension;

        // check if file has one of the following extensions
        $allowed_file_extensions = array('jpg', 'jpeg', 'gif', 'png', 'webp');

        if (in_array($file_extension,$allowed_file_extensions) === false) {
            $file_error = 1;
        }

        //Check File Size
        if ($file_size > 2097152) {
            $file_error = 1;
        }

        if ($file_error == 0) {
            // directory in which the uploaded file will be moved
            $upload_file_dir = "../uploads/users/$first_user_id/";
            $dest_path = $upload_file_dir . $new_file_name;

            move_uploaded_file($file_tmp_path, $dest_path);

            //Set Avatar
            mysqli_query($mysqli,"UPDATE users SET user_avatar = '$new_file_name' WHERE user_id = $first_user_id");

            $_SESSION['alert_message'] = 'File successfully uploaded.';
        } else {

            $_SESSION['alert_message'] = 'There was an error moving the file to upload directory. Please make sure the upload directory is writable by web server.';
        }
    }

    //Create Settings
    mysqli_query($mysqli,"INSERT INTO user_settings SET user_id = $first_user_id");

    $_SESSION['alert_message'] = "User <strong>$name</strong> created";

    header("Location: ?company");
    exit;

}

if (isset($_POST['add_company_settings'])) {

    if (empty($_SESSION['setup_user_created'])) {
        http_response_code(403);
        exit('Company setup is only available to the session that just created the first user.');
    }

    $name = sanitizeInput($_POST['name']);
    $country = sanitizeInput($_POST['country']);
    $address = sanitizeInput($_POST['address']);
    $city = sanitizeInput($_POST['city']);
    $state = sanitizeInput($_POST['state']);
    $zip = sanitizeInput($_POST['zip']);
    $phone = preg_replace("/[^0-9]/", '',$_POST['phone']);
    $email = sanitizeInput($_POST['email']);
    $website = sanitizeInput($_POST['website']);
    $tax_id = sanitizeInput($_POST['tax_id']);

    mysqli_query($mysqli,"INSERT INTO companies SET company_name = '$name', company_address = '$address', company_city = '$city', company_state = '$state', company_zip = '$zip', company_country = '$country', company_phone = '$phone', company_email = '$email', company_website = '$website', company_tax_id = '$tax_id'");

    //Check to see if a file is attached
    if ($_FILES['file']['tmp_name'] != '') {

        // get details of the uploaded file
        $file_error = 0;
        $file_tmp_path = $_FILES['file']['tmp_name'];
        $file_name = $_FILES['file']['name'];
        $file_size = $_FILES['file']['size'];
        $file_type = $_FILES['file']['type'];
        $file_name_parts = explode('.', $_FILES['file']['name']);
        $file_extension = strtolower(end($file_name_parts));

        // sanitize file-name
        $new_file_name = md5(time() . $file_name) . '.' . $file_extension;

        // check if file has one of the following extensions
        $allowed_file_extensions = array('jpg', 'jpeg', 'png');

        if (in_array($file_extension,$allowed_file_extensions) === false) {
            $file_error = 1;
        }

        //Check File Size
        if ($file_size > 2097152) {
            $file_error = 1;
        }

        if ($file_error == 0) {
            // directory in which the uploaded file will be moved
            $upload_file_dir = "../uploads/settings/";
            $dest_path = $upload_file_dir . $new_file_name;

            move_uploaded_file($file_tmp_path, $dest_path);

            mysqli_query($mysqli,"UPDATE companies SET company_logo = '$new_file_name' WHERE company_id = 1");

            $_SESSION['alert_message'] = 'File successfully uploaded.';
        } else {

            $_SESSION['alert_message'] = 'There was an error moving the file to upload directory. Please make sure the upload directory is writable by web server.';
        }
    }

    // db.sql is a schema snapshot older than LATEST_DATABASE_VERSION. Record the version it really is (its marker
    // line) so the migrations written after it run below; stamping LATEST_DATABASE_VERSION here skipped them, and a
    // browser install then lacked every column they add (same logic as scripts/setup_cli.php).
    $latest_database_version = LATEST_DATABASE_VERSION;
    if (preg_match('/^-- RIVETIT_SCHEMA_VERSION: ([0-9.]+)$/m', (string) file_get_contents(__DIR__ . '/../db.sql', false, null, 0, 2048), $schema_marker)) {
        $latest_database_version = $schema_marker[1];
    }
    // ON DUPLICATE KEY UPDATE because the ?user step may already have seeded this
    // row via setCanonicalVaultKey() - a plain INSERT would now collide on the
    // company_id primary key and abort setup. Deliberately does NOT touch
    // config_vault_canonical_key: that column is written only by
    // setCanonicalVaultKey(), and clobbering it here would destroy the vault key
    // for every credential created up to this point.
    // config_module_enable_ticket_charges = 0: the column defaults to 1, but ticket charges are billing and
    // Settings > Modules neither offers them nor saves them as anything but 0 (admin/post/settings_module.php).
    // Also in the UPDATE part, because the ?user step may already have created this row with the column default.
    mysqli_query($mysqli,"INSERT INTO settings SET company_id = 1, config_current_database_version = '$latest_database_version', config_invoice_prefix = 'INV-', config_invoice_next_number = 1, config_recurring_invoice_prefix = 'REC-', config_invoice_overdue_reminders = '1,3,7', config_quote_prefix = 'QUO-', config_quote_next_number = 1, config_default_net_terms = 30, config_ticket_next_number = 1, config_ticket_prefix = 'TCK-', config_module_enable_ticket_charges = 0
        ON DUPLICATE KEY UPDATE config_current_database_version = VALUES(config_current_database_version), config_module_enable_ticket_charges = 0");

    // Note: the canonical vault key is seeded in the ?user step above (add_user),
    // not here - $site_encryption_master_key only exists in that earlier request's
    // scope, since the master key is minted at the same time it's wrapped for the
    // first user's password.

    // Create Categories
    // Referral Examples
    mysqli_query($mysqli,"INSERT INTO categories SET category_name = 'Friend', category_type = 'Referral', category_color = 'blue'");
    mysqli_query($mysqli,"INSERT INTO categories SET category_name = 'Search', category_type = 'Referral', category_color = 'orange'");
    mysqli_query($mysqli,"INSERT INTO categories SET category_name = 'Social Media', category_type = 'Referral', category_color = 'green'");
    mysqli_query($mysqli,"INSERT INTO categories SET category_name = 'Email', category_type = 'Referral', category_color = 'yellow'");
    mysqli_query($mysqli,"INSERT INTO categories SET category_name = 'Partner', category_type = 'Referral', category_color = 'purple'");
    mysqli_query($mysqli,"INSERT INTO categories SET category_name = 'Event', category_type = 'Referral', category_color = 'red'");
    mysqli_query($mysqli,"INSERT INTO categories SET category_name = 'Affiliate', category_type = 'Referral', category_color = 'pink'");
    mysqli_query($mysqli,"INSERT INTO categories SET category_name = 'Department', category_type = 'Referral', category_color = 'lightblue'");

    // Default Calendar
    mysqli_query($mysqli,"INSERT INTO calendars SET calendar_name = 'Default', calendar_color = 'blue'");

    // Add default ticket statuses
    mysqli_query($mysqli, "INSERT INTO ticket_statuses SET ticket_status_name = 'New', ticket_status_color = '#dc3545'"); // Default ID for new tickets is 1
    mysqli_query($mysqli, "INSERT INTO ticket_statuses SET ticket_status_name = 'Open', ticket_status_color = '#007bff'"); // 2
    mysqli_query($mysqli, "INSERT INTO ticket_statuses SET ticket_status_name = 'On Hold', ticket_status_color = '#28a745'"); // 3
    mysqli_query($mysqli, "INSERT INTO ticket_statuses SET ticket_status_name = 'Resolved', ticket_status_color = '#343a40'"); // 4 (was auto-close)
    mysqli_query($mysqli, "INSERT INTO ticket_statuses SET ticket_status_name = 'Closed', ticket_status_color = '#343a40'"); // 5
    mysqli_query($mysqli, "INSERT INTO ticket_statuses SET ticket_status_name = 'Unresolved', ticket_status_color = '#fd7e14'"); // 6

    // Add default modules
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_client', module_description = 'General department & contact management'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_support', module_description = 'Access to ticketing, assets and documentation'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_credential', module_description = 'Access to department credentials - usernames, passwords and 2FA codes'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_sales', module_description = 'Access to quotes, invoices and products'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_financial', module_description = 'Access to payments, accounts, expenses and budgets'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_reporting', module_description = 'Access to all reports'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_kb', module_description = 'Access to the knowledge base'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_rmm', module_description = 'Access to RMM device monitoring and dashboards'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_rmm_alerts', module_description = 'View RMM alerts'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_rmm_alerts_ack', module_description = 'Acknowledge and resolve RMM alerts'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_rmm_scripts', module_description = 'Run RMM scripts on managed endpoints'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_rmm_sync', module_description = 'Trigger RMM integration syncs'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_rmm_remote_connect', module_description = 'Launch remote sessions to managed endpoints'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_rmm_exec_final', module_description = 'Give the final approval of RMM script runs'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_rmm_exec_control', module_description = 'Suspend RMM script execution and read the execution audit'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_training', module_description = 'Training: courses, content, quizzes, records and reports'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_training_kiosk', module_description = 'Training kiosks and learner PINs (grants impersonation ability)'");
    mysqli_query($mysqli, "INSERT INTO modules SET module_name = 'module_assets', module_description = 'Access to assets, without ticketing or documentation'"); // DB 2.6.95 (roles audit P4)

    // Add default roles
    mysqli_query($mysqli, "INSERT INTO user_roles SET role_id = 1, role_name = 'Accountant', role_description = 'Built-in - Limited access to financial-focused modules'");
    mysqli_query($mysqli, "INSERT INTO user_role_permissions SET user_role_id = 1, module_id = 1, user_role_permission_level = 1"); // Read clients
    mysqli_query($mysqli, "INSERT INTO user_role_permissions SET user_role_id = 1, module_id = 2, user_role_permission_level = 1"); // Read support
    mysqli_query($mysqli, "INSERT INTO user_role_permissions SET user_role_id = 1, module_id = 4, user_role_permission_level = 1"); // Read sales
    mysqli_query($mysqli, "INSERT INTO user_role_permissions SET user_role_id = 1, module_id = 5, user_role_permission_level = 2"); // Modify financial
    mysqli_query($mysqli, "INSERT INTO user_role_permissions SET user_role_id = 1, module_id = 6, user_role_permission_level = 1"); // Read reports

    mysqli_query($mysqli, "INSERT INTO user_roles SET role_id = 2, role_name = 'Technician', role_description = 'Built-in - Limited access to technical-focused modules'");
    mysqli_query($mysqli, "INSERT INTO user_role_permissions SET user_role_id = 2, module_id = 1, user_role_permission_level = 2"); // Modify clients
    mysqli_query($mysqli, "INSERT INTO user_role_permissions SET user_role_id = 2, module_id = 2, user_role_permission_level = 2"); // Modify support
    mysqli_query($mysqli, "INSERT INTO user_role_permissions SET user_role_id = 2, module_id = 3, user_role_permission_level = 2"); // Modify credentials
    mysqli_query($mysqli, "INSERT INTO user_role_permissions SET user_role_id = 2, module_id = 4, user_role_permission_level = 2"); // Modify sales
    // Knowledge base: technicians write articles (module_kb Modify). Reporting is deliberately NOT seeded: reports are company-wide, so an administrator grants it per install.
    mysqli_query($mysqli, "INSERT INTO user_role_permissions (user_role_id, module_id, user_role_permission_level) SELECT 2, module_id, 2 FROM modules WHERE module_name = 'module_kb'");

    // Assets (module_assets, DB 2.6.95) at each built-in role's Tickets/assets/docs level, as the 2.6.95 migration grants.
    mysqli_query($mysqli, "INSERT INTO user_role_permissions (user_role_id, module_id, user_role_permission_level) SELECT 1, module_id, 1 FROM modules WHERE module_name = 'module_assets'"); // Read assets
    mysqli_query($mysqli, "INSERT INTO user_role_permissions (user_role_id, module_id, user_role_permission_level) SELECT 2, module_id, 2 FROM modules WHERE module_name = 'module_assets'"); // Modify assets

    mysqli_query($mysqli, "INSERT INTO user_roles SET role_id = 3, role_name = 'Administrator', role_description = 'Built-in - Full administrative access to all modules (including user management)', role_is_admin = 1");

    // Custom Links: a "Docs" link only when there are published docs (APP_DOCS_URL is empty while APP_REPO_PUBLIC is 0)
    if (APP_DOCS_URL !== '') {
        mysqli_query($mysqli,"INSERT INTO custom_links SET custom_link_name = 'Docs', custom_link_uri = '" . mysqli_real_escape_string($mysqli, APP_DOCS_URL) . "', custom_link_new_tab = 1, custom_link_icon = 'question-circle'");
    }

    // network_interfaces
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Ethernet', category_type = 'network_interface', category_order = 1"); // 1
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'SFP', category_type = 'network_interface', category_order = 2"); // 2
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'SFP+', category_type = 'network_interface', category_order = 3"); // 3
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'QSFP28', category_type = 'network_interface', category_order = 4"); // 4
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'QSFP-DD', category_type = 'network_interface', category_order = 5"); // 5
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Coaxial', category_type = 'network_interface', category_order = 6"); // 6
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Fiber', category_type = 'network_interface', category_order = 7"); // 7
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'WiFi', category_type = 'network_interface', category_order = 8"); // 8

    // Asset statuses
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Ready to Deploy', category_description = 'Asset is configured and ready to be assigned', category_type = 'asset_status', category_color = '#0dcaf0', category_order = 1"); // 1
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Deployed', category_description = 'Asset is actively in use and assigned to a department or location', category_type = 'asset_status', category_color = '#198754', category_order = 2"); // 2
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Out for Repair', category_description = 'Asset has been sent out for servicing or repair', category_type = 'asset_status', category_color = '#fd7e14', category_order = 3"); // 3
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Lost', category_description = 'Asset location is unknown and cannot be accounted for', category_type = 'asset_status', category_color = '#dc3545', category_order = 4"); // 4
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Stolen', category_description = 'Asset has been reported stolen', category_type = 'asset_status', category_color = '#dc3545', category_order = 5"); // 5
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Retired', category_description = 'Asset has been decommissioned and is no longer in service', category_type = 'asset_status', category_color = '#6c757d', category_order = 6"); // 6

    // Contact note types
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Call', category_description = 'Phone call with a department or contact', category_icon = 'fa-phone-alt', category_type = 'contact_note_type', category_order = 1"); // 1
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Email', category_description = 'Email correspondence with a department or contact', category_icon = 'fa-envelope', category_type = 'contact_note_type', category_order = 2"); // 2
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Meeting', category_description = 'Scheduled meeting with a department or contact', category_icon = 'fa-handshake', category_type = 'contact_note_type', category_order = 3"); // 3
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'In Person', category_description = 'In person visit or on-site interaction', category_icon = 'fa-people-arrows', category_type = 'contact_note_type', category_order = 4"); // 4
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Note', category_description = 'General note or internal comment', category_icon = 'fa-sticky-note', category_type = 'contact_note_type', category_order = 5"); // 5

    // Rack Types
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = '2-Post Open Frame', category_description = 'Two-post open frame rack for patch panels and lightweight equipment', category_type = 'rack_type', category_order = 1"); // 1
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = '4-Post Open Frame', category_description = 'Four-post open frame rack for servers and heavier equipment', category_type = 'rack_type', category_order = 2"); // 2
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = '4-Post Enclosed Cabinet', category_description = 'Four-post enclosed cabinet with doors and sides for secure equipment housing', category_type = 'rack_type', category_order = 3"); // 3
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Wall-Mount Open', category_description = 'Open frame rack mounted directly to a wall for small deployments', category_type = 'rack_type', category_order = 4"); // 4
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Wall-Mount Enclosed', category_description = 'Enclosed cabinet rack mounted to a wall with a locking door', category_type = 'rack_type', category_order = 5"); // 5
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Other', category_description = 'Rack type does not fit any standard category', category_type = 'rack_type', category_order = 6"); // 6

    // Software Types
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Software as a Service (SaaS)', category_description = 'Cloud-hosted software accessed via a web browser or API', category_type = 'software_type', category_order = 1"); // 1
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Productivity Suite', category_description = 'Bundled office and collaboration tools such as Microsoft 365 or Google Workspace', category_type = 'software_type', category_order = 2"); // 2
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Web Application', category_description = 'Application hosted on a web server and accessed through a browser', category_type = 'software_type', category_order = 3"); // 3
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Desktop Application', category_description = 'Application installed and run locally on a workstation or laptop', category_type = 'software_type', category_order = 4"); // 4
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Mobile Application', category_description = 'Application installed and run on a mobile device or tablet', category_type = 'software_type', category_order = 5"); // 5
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Security Software', category_description = 'Software providing antivirus, endpoint protection, or security monitoring', category_type = 'software_type', category_order = 6"); // 6
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'System Software', category_description = 'Low-level software managing hardware resources and system operations', category_type = 'software_type', category_order = 7"); // 7
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Operating System', category_description = 'Core software managing hardware and providing a platform for applications', category_type = 'software_type', category_order = 8"); // 8
    mysqli_query($mysqli, "INSERT INTO categories SET category_name = 'Other', category_description = 'Software type does not fit any standard category', category_type = 'software_type', category_order = 9"); // 9

    // Apply every migration after the db.sql snapshot (one run applies them all).
    if (version_compare(LATEST_DATABASE_VERSION, $latest_database_version, '>') && !defined('CURRENT_DATABASE_VERSION')) {
        define('CURRENT_DATABASE_VERSION', $latest_database_version);
        require_once __DIR__ . '/../admin/database_updates.php';
    }

    $_SESSION['alert_message'] = "Company <strong>$name</strong> created";

    header("Location: ?localization");

}

if (isset($_POST['add_localization_settings'])) {

    if (empty($_SESSION['setup_user_created'])) {
        http_response_code(403);
        exit('Localization setup is only available to the session that just created the first user.');
    }

    $locale = sanitizeInput($_POST['locale']);
    $currency_code = sanitizeInput($_POST['currency_code']);
    $timezone = sanitizeInput($_POST['timezone']);

    mysqli_query($mysqli,"UPDATE companies SET company_locale = '$locale', company_currency = '$currency_code' WHERE company_id = 1");

    mysqli_query($mysqli,"UPDATE settings SET config_timezone = '$timezone' WHERE company_id = 1");

    $_SESSION['alert_message'] = "Localization Info saved";

    header("Location: ?telemetry");

}

if (isset($_POST['add_telemetry'])) {

    // IT-RT2: closing the wizard is only for the session that created the first user (it used to close setup for any visitor, even with no user yet)
    if (empty($_SESSION['setup_user_created'])) {
        http_response_code(403);
        exit('Only the browser session that created the first user can finish the setup. If that session is gone, add  $config_enable_setup = 0;  to config.php by hand once the company and user exist.');
    }

    // Telemetry was removed: this step used to POST installation/company details to the upstream
    // ITFlow project's telemetry.itflow.org, opt-in, if 'share_data' was checked. RivetIT sends
    // nothing anywhere. config_telemetry keeps its schema default (0); no migration needed.

    //final setup stages
    $myfile = fopen("../config.php", "a");

    $txt = "\$config_enable_setup = 0;\n\n";

    fwrite($myfile, $txt);

    fclose($myfile);
    setupConfigChanged(realpath("../config.php") ?: "../config.php");

    unset($_SESSION['setup_user_created']);   // IT-RT2: the marker is single use

    header("Location: ../login.php");
    exit;

}

?>

<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="x-ua-compatible" content="ie=edge">

    <title><?= htmlspecialchars(APP_NAME) ?> Setup</title>
    <link rel="icon" href="/favicon.ico" sizes="32x32">
    <link rel="icon" href="<?= htmlspecialchars(APP_FAVICON_URL) ?>" type="image/svg+xml">

    <!-- Font Awesome Icons -->
    <link rel="stylesheet" href="/plugins/fontawesome-free/css/all.min.css">
    <!-- Theme style -->
    <link rel="stylesheet" href="/plugins/adminlte/css/adminlte.min.css">
    <!-- Custom Style Sheet -->
    <link href="/plugins/select2/css/select2.min.css" rel="stylesheet" type="text/css">
    <link href="/plugins/select2-bootstrap4-theme/select2-bootstrap4.min.css" rel="stylesheet" type="text/css">
    <link rel="stylesheet" href="/css/file_upload.css?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/css/file_upload.css') ?>">

</head>

<body class="hold-transition sidebar-mini">

<div class="wrapper text-sm">

    <!-- Navbar -->
    <nav class="main-header navbar navbar-expand navbar-primary navbar-dark">

        <!-- Left navbar links -->
        <ul class="navbar-nav">
            <li class="nav-item">
                <a class="nav-link" data-widget="pushmenu" href="#"><i class="fas fa-bars"></i></a>
            </li>
        </ul>

        <!-- Right navbar links -->
        <ul class="navbar-nav">
        </ul>
    </nav>
    <!-- /.navbar -->

    <!-- Main Sidebar Container -->
    <aside class="main-sidebar sidebar-dark-primary elevation-4">

        <!-- Brand Logo -->
        <a href="<?= htmlspecialchars(APP_WEBSITE_URL !== '' ? APP_WEBSITE_URL : 'index.php') ?>" class="brand-link">
            <h3 class="brand-text font-weight-light"><img src="<?= htmlspecialchars(APP_LOGO_MARK_URL) ?>" alt="" width="28" height="28" class="mr-2" style="vertical-align:-6px"><span class="text-bold"><?= htmlspecialchars(APP_NAME) ?></span></h3>
        </a>

        <!-- Sidebar -->
        <div class="sidebar">

            <!-- Sidebar Menu -->
            <nav class="mt-2">
                <ul class="nav nav-pills nav-sidebar flex-column" data-widget="treeview" role="menu" data-accordion="false">
                    <li class="nav-item">
                        <a href="index.php" class="nav-link <?php if (!isset($_GET) || empty($_GET)) { echo 'active'; } ?>">
                            <i class="nav-icon fas fa-home text-info"></i>
                            <p>Welcome</p>
                        </a>
                    </li>

                    <li class="nav-item">
                        <a href="?checks" class="nav-link <?php if (isset($_GET['checks'])) { echo "active"; } ?>">
                            <i class="nav-icon fas fa-check"></i>
                            <p>1 - Checks</p>
                        </a>
                    </li>

                    <li class="nav-item">
                        <a href="?database" class="nav-link <?php if (isset($_GET['database'])) { echo "active"; } ?>">
                            <i class="nav-icon fas fa-database"></i>
                            <p>2 - Database</p>
                        </a>
                    </li>

                    <li class="nav-item">
                        <a href="?user" class="nav-link <?php if (isset($_GET['user'])) { echo "active"; } ?>">
                            <i class="nav-icon fas fa-user"></i>
                            <p>3 - User</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="?company" class="nav-link <?php if (isset($_GET['company'])) { echo "active"; } ?>">
                            <i class="nav-icon fas fa-briefcase"></i>
                            <p>4 - Company</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="?localization" class="nav-link <?php if (isset($_GET['localization'])) { echo "active"; } ?>">
                            <i class="nav-icon fas fa-globe-americas"></i>
                            <p>5 - Region and Language</p>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="?telemetry" class="nav-link <?php if (isset($_GET['telemetry'])) { echo "active"; } ?>">
                            <i class="nav-icon fas fa-share-alt"></i>
                            <p>6 - Privacy</p>
                        </a>
                    </li>

                    <li class="nav-header">Utilities</li>

                    <li class="nav-item">
                        <a href="?restore" class="nav-link <?php if (isset($_GET['restore'])) { echo "active"; } ?>">
                            <i class="nav-icon fas fa-upload text-warning"></i>
                            <p>Restore Backup</p>
                        </a>
                    </li>
                </ul>
            </nav>
        </div>
    </aside>

    <!-- Content Wrapper. Contains page content -->
    <div class="content-wrapper">

        <!-- Main content -->
        <div class="content mt-3">
            <div class="container-fluid">

                <?php
                //Alert Feedback
                if (!empty($_SESSION['alert_message'])) {
                    ?>
                    <div class="alert alert-info" id="alert">
                        <?php echo nullable_htmlentities($_SESSION['alert_message']); ?>
                        <button class='close' data-dismiss='alert'>&times;</button>
                    </div>
                    <?php
                    $_SESSION['alert_type'] = '';
                    $_SESSION['alert_message'] = '';
                }
                ?>

                <?php if (isset($_GET['checks'])) {

                    $checks = [];

                    // Section: PHP Extensions
                    $phpExtensions = [];
                    $extensions = [
                        'php-mysqli' => 'mysqli',
                        'php-intl' => 'intl',
                        'php-curl' => 'curl',
                        'php-mbstring' => 'mbstring',
                        'php-gd' => 'gd',
                        'php-xml' => 'xml',
                    ];

                    foreach ($extensions as $name => $ext) {
                        $loaded = extension_loaded($ext);
                        $phpExtensions[] = [
                            'name' => "$name installed",
                            'passed' => $loaded,
                            'value' => $loaded ? 'Installed' : 'Not Installed',
                        ];
                    }

                    // Section: PHP Configuration
                    $phpConfig = [];

                    // Check if shell_exec is enabled
                    $disabled_functions = explode(',', ini_get('disable_functions'));
                    $disabled_functions = array_map('trim', $disabled_functions);
                    $shell_exec_enabled = !in_array('shell_exec', $disabled_functions);

                    $phpConfig[] = [
                        'name' => 'shell_exec is enabled',
                        'passed' => $shell_exec_enabled,
                        'value' => $shell_exec_enabled ? 'Enabled' : 'Disabled',
                    ];

                    // Check upload_max_filesize and post_max_size >= 500M
                    function return_bytes($val) {
                        $val = trim($val);
                        $unit = strtolower(substr($val, -1));
                        $num = (float)$val;
                        switch ($unit) {
                            case 'g':
                                $num *= 1024;
                            case 'm':
                                $num *= 1024;
                            case 'k':
                                $num *= 1024;
                        }
                        return $num;
                    }

                    $required_bytes = 500 * 1024 * 1024; // 500M in bytes

                    $upload_max_filesize = ini_get('upload_max_filesize');
                    $post_max_size = ini_get('post_max_size');

                    $upload_passed = return_bytes($upload_max_filesize) >= $required_bytes;
                    $post_passed = return_bytes($post_max_size) >= $required_bytes;

                    $phpConfig[] = [
                        'name' => 'upload_max_filesize >= 500M',
                        'passed' => $upload_passed,
                        'value' => $upload_max_filesize,
                    ];

                    $phpConfig[] = [
                        'name' => 'post_max_size >= 500M',
                        'passed' => $post_passed,
                        'value' => $post_max_size,
                    ];

                    // Check PHP version >= 8.2.0
                    $php_version = PHP_VERSION;
                    $php_passed = version_compare($php_version, '8.2.0', '>=');

                    $phpConfig[] = [
                        'name' => 'PHP version >= 8.2.0',
                        'passed' => $php_passed,
                        'value' => $php_version,
                    ];

                    // Section: Shell Commands
                    $shellCommands = [];

                    if ($shell_exec_enabled) {
                        $commands = ['whois', 'dig', 'git'];

                        foreach ($commands as $command) {
                            $which = trim(shell_exec("which $command 2>/dev/null"));
                            $exists = !empty($which);
                            $shellCommands[] = [
                                'name' => "Command '$command' available",
                                'passed' => $exists,
                                'value' => $exists ? $which : 'Not Found',
                            ];
                        }
                    } else {
                        // If shell_exec is disabled, mark commands as unavailable
                        foreach (['whois', 'dig', 'git'] as $command) {
                            $shellCommands[] = [
                                'name' => "Command '$command' available",
                                'passed' => false,
                                'value' => 'shell_exec Disabled',
                            ];
                        }
                    }

                    // Section: SSL Checks
                    $sslChecks = [];

                    // Check if accessing via HTTPS
                    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || $_SERVER['SERVER_PORT'] == 443;
                    $sslChecks[] = [
                        'name' => 'Accessing via HTTPS',
                        'passed' => $https,
                        'value' => $https ? 'Yes' : 'No',
                    ];

                    // SSL Certificate Validity Check
                    if ($https) {
                        $streamContext = stream_context_create(["ssl" => ["capture_peer_cert" => true]]);
                        $socket = @stream_socket_client("ssl://{$_SERVER['HTTP_HOST']}:443", $errno, $errstr, 30, STREAM_CLIENT_CONNECT, $streamContext);

                        if ($socket) {
                            $params = stream_context_get_params($socket);
                            $cert = $params['options']['ssl']['peer_certificate'];
                            $certInfo = openssl_x509_parse($cert);

                            $validFrom = $certInfo['validFrom_time_t'];
                            $validTo = $certInfo['validTo_time_t'];
                            $currentTime = time();

                            $certValid = ($currentTime >= $validFrom && $currentTime <= $validTo);

                            $sslChecks[] = [
                                'name' => 'SSL Certificate is valid',
                                'passed' => $certValid,
                                'value' => $certValid ? 'Valid' : 'Invalid or Expired',
                            ];
                        } else {
                            $sslChecks[] = [
                                'name' => 'SSL Certificate is valid',
                                'passed' => false,
                                'value' => 'Unable to retrieve certificate',
                            ];
                        }
                    } else {
                        $sslChecks[] = [
                            'name' => 'SSL Certificate is valid',
                            'passed' => false,
                            'value' => 'Not using HTTPS',
                        ];
                    }

                    // Section: Domain Checks
                    $domainChecks = [];

                    // Check if the site has a valid FQDN
                    $fqdn = $_SERVER['HTTP_HOST'];
                    $isValidFqdn = (bool) filter_var('http://' . $fqdn, FILTER_VALIDATE_URL) && preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/i', $fqdn);

                    $domainChecks[] = [
                        'name' => 'Site has a valid FQDN',
                        'passed' => $isValidFqdn,
                        'value' => $fqdn,
                    ];

                    // Section: File Permissions
                    $filePermissions = [];

                    // Check if web user has write access to webroot directory
                    $webroot = $_SERVER['DOCUMENT_ROOT'];
                    $writable = is_writable($webroot);
                    $filePermissions[] = [
                        'name' => 'Web user has write access to webroot directory',
                        'passed' => $writable,
                        'value' => $webroot,
                    ];
                    ?>

                    <div class="card card-dark">
                        <div class="card-header">
                            <h3 class="card-title"><i class="fas fa-fw fa-check mr-2"></i>Step 1 - Setup Checks</h3>
                        </div>
                        <div class="card-body">
                            <table class="table table-sm table-bordered">
                                <tbody>
                                    <!-- PHP Extensions Section -->
                                    <tr class="bg-light">
                                        <th colspan="3">PHP Extensions</th>
                                    </tr>
                                    <?php foreach ($phpExtensions as $check): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($check['name']); ?></td>
                                            <td style="width: 50px; text-align: center;">
                                                <?php if ($check['passed']): ?>
                                                    <i class="fa fa-check" style="color:green"></i>
                                                <?php else: ?>
                                                    <i class="fa fa-times" style="color:red"></i>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= htmlspecialchars($check['value']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>

                                    <!-- PHP Configuration Section -->
                                    <tr class="bg-light">
                                        <th colspan="3">PHP Configuration</th>
                                    </tr>
                                    <?php foreach ($phpConfig as $check): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($check['name']); ?></td>
                                            <td style="width: 50px; text-align: center;">
                                                <?php if ($check['passed']): ?>
                                                    <i class="fa fa-check" style="color:green"></i>
                                                <?php else: ?>
                                                    <i class="fa fa-times" style="color:red"></i>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= htmlspecialchars($check['value']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>

                                    <!-- Shell Commands Section -->
                                    <tr class="bg-light">
                                        <th colspan="3">Shell Commands</th>
                                    </tr>
                                    <?php foreach ($shellCommands as $check): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($check['name']); ?></td>
                                            <td style="width: 50px; text-align: center;">
                                                <?php if ($check['passed']): ?>
                                                    <i class="fa fa-check" style="color:green"></i>
                                                <?php else: ?>
                                                    <i class="fa fa-times" style="color:red"></i>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= htmlspecialchars($check['value']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>

                                    <!-- SSL Checks Section -->
                                    <tr class="bg-light">
                                        <th colspan="3">SSL Checks</th>
                                    </tr>
                                    <?php foreach ($sslChecks as $check): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($check['name']); ?></td>
                                            <td style="width: 50px; text-align: center;">
                                                <?php if ($check['passed']): ?>
                                                    <i class="fa fa-check" style="color:green"></i>
                                                <?php else: ?>
                                                    <i class="fa fa-times" style="color:red"></i>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= htmlspecialchars($check['value']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>

                                    <!-- Domain Checks Section -->
                                    <tr class="bg-light">
                                        <th colspan="3">Domain Checks</th>
                                    </tr>
                                    <?php foreach ($domainChecks as $check): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($check['name']); ?></td>
                                            <td style="width: 50px; text-align: center;">
                                                <?php if ($check['passed']): ?>
                                                    <i class="fa fa-check" style="color:green"></i>
                                                <?php else: ?>
                                                    <i class="fa fa-times" style="color:red"></i>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= htmlspecialchars($check['value']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>

                                    <!-- File Permissions Section -->
                                    <tr class="bg-light">
                                        <th colspan="3">File Permissions</th>
                                    </tr>
                                    <?php foreach ($filePermissions as $check): ?>
                                        <tr>
                                            <td><?= htmlspecialchars($check['name']); ?></td>
                                            <td style="width: 50px; text-align: center;">
                                                <?php if ($check['passed']): ?>
                                                    <i class="fa fa-check" style="color:green"></i>
                                                <?php else: ?>
                                                    <i class="fa fa-times" style="color:red"></i>
                                                <?php endif; ?>
                                            </td>
                                            <td><?= htmlspecialchars($check['value']); ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                </tbody>
                            </table>

                            <hr>

                            <a href="?database" class="btn btn-primary text-bold">Next (Database)<i class="fa fa-fw fa-arrow-circle-right ml-2"></i></a>
                        </div>
                    </div>

                <?php } elseif (isset($_GET['database'])) { ?>

                    <div class="card card-dark">
                        <div class="card-header">
                            <h3 class="card-title"><i class="fas fa-fw fa-database mr-2"></i>Step 2 - Connect your Database</h3>
                        </div>
                        <div class="card-body">
                            <?php
                            if (file_exists('../config.php')) {

                                echo "<p>Database is already configured. Any further changes should be made by editing the <code>config.php</code> file.</p>";

                                if (@$mysqli) {
                                    echo "<a href='?user' class='btn btn-success text-bold mt-3'>Next Step (User Setup) <i class='fa fa-fw fa-arrow-circle-right ml-2'></i></a>";
                                } else {
                                    echo "<div class='alert alert-danger mt-3'>Database connection failed. Check <code>config.php</code>.</div>";
                                }

                            } else {
                            ?>
                                <form method="post" autocomplete="off">
                                <input type="hidden" name="setup_csrf" value="<?= htmlspecialchars(setupCsrfToken(), ENT_QUOTES) ?>">

                                    <h5>Database Connection Details</h5>

                                    <div class="form-group">
                                        <label>Database Name <strong class="text-danger">*</strong></label>
                                        <div class="input-group">
                                            <div class="input-group-prepend">
                                                <span class="input-group-text"><i class="fa fa-fw fa-database"></i></span>
                                            </div>
                                            <input type="text" class="form-control" name="database" placeholder="Database name" autofocus required>
                                        </div>
                                    </div>

                                    <?php $kf_form_path = (string) (getenv('RIVETIT_KEYFILE') ?: '/etc/rivetit/keys.json'); if (file_exists($kf_form_path)) { ?>
                                    <div class="form-check mb-3">
                                        <input class="form-check-input" type="checkbox" name="use_existing_keyfile" value="1" id="use_existing_keyfile">
                                        <label class="form-check-label" for="use_existing_keyfile">Use the existing key file (<?= htmlspecialchars($kf_form_path, ENT_QUOTES) ?>) for this install</label>
                                    </div>
                                    <?php } ?>

                                    <div class="form-group">
                                        <label>Database Host <strong class="text-danger">*</strong></label>
                                        <div class="input-group">
                                            <div class="input-group-prepend">
                                                <span class="input-group-text"><i class="fa fa-fw fa-server"></i></span>
                                            </div>
                                            <input type="text" class="form-control" name="host" value="localhost" placeholder="Database Host" required>
                                        </div>
                                    </div>

                                    <br>
                                    <h5>Database Authentication Details</h5>

                                    <div class="form-group">
                                        <label>Database User <strong class="text-danger">*</strong></label>
                                        <div class="input-group">
                                            <div class="input-group-prepend">
                                                <span class="input-group-text"><i class="fa fa-fw fa-user"></i></span>
                                            </div>
                                            <input type="text" class="form-control" name="username" placeholder="Database user account" required>
                                        </div>
                                    </div>

                                    <div class="form-group">
                                        <label>Database Password <strong class="text-danger">*</strong></label>
                                        <div class="input-group">
                                            <div class="input-group-prepend">
                                                <span class="input-group-text"><i class="fa fa-fw fa-lock"></i></span>
                                            </div>
                                            <input type="password" class="form-control" data-toggle="password" name="password" placeholder="Database user password" autocomplete="new-password" required>
                                            <div class="input-group-append">
                                                <span class="input-group-text"><i class="fa fa-fw fa-eye"></i></span>
                                            </div>
                                        </div>
                                    </div>

                                    <hr>
                                    <button type="submit" name="add_database" class="btn btn-primary text-bold">
                                        Next (First User)<i class="fas fa-fw fa-arrow-circle-right ml-2"></i>
                                    </button>
                                </form>
                            <?php } ?>
                        </div>
                    </div>

                <?php } elseif (isset($_GET['restore'])) { ?>

                    <?php if (!$can_show_restore) { ?>
                        <div class="card card-danger">
                            <div class="card-header">
                                <h3 class="card-title"><i class="fas fa-exclamation-triangle mr-2"></i>Database Not Ready</h3>
                            </div>
                            <div class="card-body text-center">
                                <p>You must configure the database before restoring a backup.</p>
                                <a href="?database" class="btn btn-primary text-bold">
                                    Go to Database Setup <i class="fas fa-arrow-right ml-2"></i>
                                </a>
                            </div>
                        </div>
                    <?php } else { ?>
                        <div class="card card-dark">
                            <div class="card-header">
                                <h3 class="card-title"><i class="fas fa-fw fa-database mr-2"></i>Restore from Backup</h3>
                            </div>
                            <div class="card-body">
                                <p class="text-muted"><small>This restores a <code>.zip</code> from this app's own backup feature
                                (Settings &rarr; Backup &rarr; "Download Backup" / "Save to Server", or one pulled from your
                                configured S3-compatible remote storage). Restoring a <em>server-level disaster-recovery
                                backup</em> (an encrypted <code>backup-*.tar.gz.enc</code> from the <code>deploy/backup.sh</code>
                                scheduled timer) is a separate, command-line operation — see
                                <code>deploy/restore.sh</code> in <code>deploy/README.md</code>, not this form.</small></p>
                                <form method="post" enctype="multipart/form-data" autocomplete="off">
                                <input type="hidden" name="setup_csrf" value="<?= htmlspecialchars(setupCsrfToken(), ENT_QUOTES) ?>">
                                    <label>Restore <?= htmlspecialchars(APP_NAME) ?> Backup (.zip)</label>
                                    <input type="file" class="form-control" name="backup_zip" accept=".zip" required>
                                    <div class="form-group mt-3">
                                        <label>Backup passphrase <span class="text-muted">(only if one was set)</span></label>
                                        <input type="password" class="form-control" name="backup_passphrase"
                                               autocomplete="new-password"
                                               placeholder="Leave blank if this backup has no passphrase">
                                        <p class="text-muted mt-1 mb-0"><small>If a backup passphrase was set in Admin &rarr; Backup when this .zip was taken,
                                        its manifest (<code>backup-manifest.json.enc</code>) is encrypted with it — enter it here so this restore can
                                        recover <code>settings_enc_key</code> and keep SMTP/IMAP passwords, RMM/webhook secrets and the credential vault
                                        decrypting correctly. A wrong or missing passphrase restores nothing.</small></p>
                                        <div class="form-check mt-2">
                                            <input type="checkbox" class="form-check-input" name="restore_without_settings_key" id="restore_without_settings_key" value="1">
                                            <label class="form-check-label" for="restore_without_settings_key">Restore without the settings key (the passphrase is lost). Saved SMTP/IMAP
                                            passwords, RMM/webhook secrets and the credential vault will <strong>not</strong> be readable afterwards.</label>
                                        </div>
                                    </div>
                                    <div class="form-check mt-2">
                                        <input type="checkbox" class="form-check-input" name="restore_without_rmm_history" id="restore_without_rmm_history" value="1">
                                        <label class="form-check-label" for="restore_without_rmm_history">Restore without the device history (only asked for when the backup holds a PostgreSQL store).
                                        That history will <strong>not</strong> be restored.</label>
                                    </div>
                                    <div class="form-check mt-2">
                                        <input type="checkbox" class="form-check-input" name="skip_blocked_files" id="skip_blocked_files" value="1">
                                        <label class="form-check-label" for="skip_blocked_files">Restore without these files (only when the restore names files of a type it does not restore;
                                        they stay in the backup zip).</label>
                                    </div>
                                    <div class="form-group mt-3">
                                        <label>Original settings key <span class="text-muted">(only for a backup whose manifest has no key)</span></label>
                                        <input type="text" class="form-control font-monospace" name="settings_enc_key"
                                               autocomplete="off" spellcheck="false" placeholder="the old config.php's $config_settings_enc_key value">
                                        <p class="text-muted mt-1 mb-0"><small>Backups always encrypt the key inside the manifest. Only an old-format or hand-made
                                        backup needs this. It is checked against the fingerprint stored in the backup before it is used.</small></p>
                                    </div>
                                    <div class="form-group mt-3">
                                        <label>Database name <span class="text-muted">(only if the restore asks for it)</span></label>
                                        <input type="text" class="form-control" name="confirm_database" autocomplete="off" spellcheck="false">
                                        <p class="text-muted mt-1 mb-0"><small>A restore deletes everything in the database. Type its name when the database holds data that
                                        is not marked as this installation's own.</small></p>
                                    </div>
                                    <div class="form-check mt-3">
                                        <input type="checkbox" class="form-check-input" name="restore_even_if_version_unknown" id="restore_even_if_version_unknown" value="1">
                                        <label class="form-check-label" for="restore_even_if_version_unknown">Restore even if the version is unknown</label>
                                        <p class="text-muted mb-0"><small>Only if this backup's database version cannot be read. A backup newer than this installation is always refused.</small></p>
                                    </div>
                                    <p class="text-muted mt-2 mb-0"><small>Large restores may take several minutes. Do not close this page.</small></p>
                                    <hr>
                                    <button type="submit" name="restore" class="btn btn-primary text-bold">
                                        Restore Backup<i class="fas fa-fw fa-upload ml-2"></i>
                                    </button>
                                </form>
                            </div>
                        </div>
                    <?php } ?>

                <?php } elseif (isset($_GET['user'])) { ?>

                    <div class="card card-dark">
                        <div class="card-header">
                            <h3 class="card-title"><i class="fas fa-fw fa-user mr-2"></i>Step 3 - Create your first user</h3>
                        </div>
                        <div class="card-body">

                            <form method="post" enctype="multipart/form-data" autocomplete="off">
                                <input type="hidden" name="setup_csrf" value="<?= htmlspecialchars(setupCsrfToken(), ENT_QUOTES) ?>">
                                <div class="form-group">
                                    <label>Name <strong class="text-danger">*</strong></label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-fw fa-user"></i></span>
                                        </div>
                                        <input type="text" class="form-control" name="name" placeholder="Full Name" autofocus required>
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>Email <strong class="text-danger">*</strong></label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-fw fa-envelope"></i></span>
                                        </div>
                                        <input type="email" class="form-control" name="email" placeholder="Email Address" required>
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>Password <strong class="text-danger">*</strong></label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-fw fa-lock"></i></span>
                                        </div>
                                        <input type="password" class="form-control" data-toggle="password" name="password" placeholder="Enter a Password (12+ characters)" autocomplete="new-password" required minlength="12">
                                        <div class="input-group-append">
                                            <span class="input-group-text"><i class="fa fa-fw fa-eye"></i></span>
                                        </div>
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>Avatar</label>
                                    <input type="file" class="form-control" accept="image/*;capture=camera" name="file">
                                </div>

                                <hr>

                                <button type="submit" name="add_user" class="btn btn-primary text-bold">Next (Company details) <i class="fa fa-fw fa-arrow-circle-right"></i></button>
                            </form>
                        </div>
                    </div>

                <?php } elseif (isset($_GET['company'])) { ?>

                    <div class="card card-dark">
                        <div class="card-header">
                            <h3 class="card-title"><i class="fas fa-fw fa-briefcase mr-2"></i>Step 4 - Company Details</h3>
                        </div>
                        <div class="card-body">
                            <form method="post" enctype="multipart/form-data" autocomplete="off">
                                <input type="hidden" name="setup_csrf" value="<?= htmlspecialchars(setupCsrfToken(), ENT_QUOTES) ?>">

                                <div class="form-group">
                                    <label>Company Name <strong class="text-danger">*</strong></label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-fw fa-building"></i></span>
                                        </div>
                                        <input type="text" class="form-control" name="name" placeholder="Company Name" autofocus required>
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>Logo</label>
                                    <input type="file" class="form-control" name="file" accept=".jpg, .jpeg, .png">
                                </div>

                                <div class="form-group">
                                    <label>Address</label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-fw fa-map-marker-alt"></i></span>
                                        </div>
                                        <input type="text" class="form-control" name="address" placeholder="Street Address">
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>City</label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-fw fa-city"></i></span>
                                        </div>
                                        <input type="text" class="form-control" name="city" placeholder="City">
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>State / Province</label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-fw fa-flag"></i></span>
                                        </div>
                                        <input type="text" class="form-control" name="state" placeholder="State or Province">
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>Postal Code</label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fab fa-fw fa-usps"></i></span>
                                        </div>
                                        <input type="text" class="form-control" name="zip" placeholder="Zip or Postal Code">
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>Country <strong class="text-danger">*</strong></label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-fw fa-globe-americas"></i></span>
                                        </div>
                                        <select class="form-control select2" name="country" required>
                                            <option value="">Country</option>
                                            <?php foreach($countries_array as $country_name) { ?>
                                                <option><?php echo $country_name; ?></option>
                                            <?php } ?>
                                        </select>
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>Phone</label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-fw fa-phone"></i></span>
                                        </div>
                                        <input type="tel" class="form-control" name="phone" placeholder="Phone Number">
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>Email</label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-fw fa-envelope"></i></span>
                                        </div>
                                        <input type="email" class="form-control" name="email" placeholder="Company Email address eg: info@company.com">
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>Website</label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-fw fa-globe"></i></span>
                                        </div>
                                        <input type="text" class="form-control" name="website" placeholder="Website address">
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>Tax ID</label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-fw fa-balance-scale"></i></span>
                                        </div>
                                        <input type="text" class="form-control" name="tax_id" placeholder="Tax ID" maxlength="200">
                                    </div>
                                </div>

                                <hr>

                                <button type="submit" name="add_company_settings" class="btn btn-primary text-bold">
                                    Next (Localization)<i class="fas fa-fw fa-arrow-circle-right ml-2"></i>
                                </button>

                            </form>
                        </div>
                    </div>

                <?php } elseif (isset($_GET['localization'])) { ?>

                    <div class="card card-dark">
                        <div class="card-header">
                            <h3 class="card-title"><i class="fas fa-fw fa-globe-americas mr-2"></i>Step 5 - Region and Language</h3>
                        </div>
                        <div class="card-body">
                            <form method="post" autocomplete="off">
                                <input type="hidden" name="setup_csrf" value="<?= htmlspecialchars(setupCsrfToken(), ENT_QUOTES) ?>">

                                <div class="form-group">
                                    <label>Language <strong class="text-danger">*</strong></label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-fw fa-language"></i></span>
                                        </div>
                                        <select class="form-control select2" name="locale" required>
                                            <option value="">Select a Language</option>
                                            <?php foreach($locales_array as $locale_code => $locale_name) { ?>
                                                <option value="<?php echo $locale_code; ?>"><?php echo $locale_name; ?></option>
                                            <?php } ?>
                                        </select>
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>Currency <strong class="text-danger">*</strong></label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-fw fa-money-bill"></i></span>
                                        </div>
                                        <select class="form-control select2" name="currency_code" required>
                                            <option value="">Select a Currency</option>
                                            <?php foreach($currencies_array as $currency_code => $currency_name) { ?>
                                                <option value="<?php echo $currency_code; ?>"><?php echo "$currency_code - $currency_name"; ?></option>
                                            <?php } ?>
                                        </select>
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label>Timezone <strong class="text-danger">*</strong></label>
                                    <div class="input-group">
                                        <div class="input-group-prepend">
                                            <span class="input-group-text"><i class="fa fa-fw fa-business-time"></i></span>
                                        </div>
                                        <select class="form-control select2" name="timezone" required>
                                            <option value="">Select a Timezone</option>
                                            <?php foreach ($timezones as $tz) { ?>
                                                <option value="<?php echo $tz; ?>"><?php echo $tz; ?></option>
                                            <?php } ?>
                                        </select>
                                    </div>
                                </div>

                                <hr>

                                <button type="submit" name="add_localization_settings" class="btn btn-primary text-bold">
                                    Next (Privacy)<i class="fas fa-fw fa-arrow-circle-right ml-2"></i>
                                </button>

                            </form>
                        </div>
                    </div>


                <?php } elseif (isset($_GET['telemetry'])) { ?>

                    <div class="card card-dark">
                        <div class="card-header">
                            <h3 class="card-title"><i class="fas fa-fw fa-shield-alt mr-2"></i>Step 6 - Privacy</h3>
                        </div>
                        <div class="card-body">
                            <form method="post" autocomplete="off">
                                <input type="hidden" name="setup_csrf" value="<?= htmlspecialchars(setupCsrfToken(), ENT_QUOTES) ?>">
                                <p class="text-muted mb-0"><small><?= htmlspecialchars(APP_NAME) ?> does not collect or send telemetry. Nothing about this installation is ever sent anywhere.</small></p>

                                <hr>

                                <h5>Post installation steps: </h5>
                                <?php if (APP_DOCS_URL !== '') { ?>
                                <p>A few <a href="<?= htmlspecialchars(APP_DOCS_URL) ?>" target="_blank" rel="noopener">housekeeping steps</a> are required to ensure everything runs smoothly, namely:</p>
                                <ul>
                                    <li><a href="<?= htmlspecialchars(APP_DOCS_URL) ?>" target="_blank" rel="noopener">Setup backups</a></li>
                                    <li><a href="<?= htmlspecialchars(APP_DOCS_URL) ?>" target="_blank" rel="noopener">Setup cron</a> *If Installing via script cron jobs will be automatically setup for you.</li>
                                <?php } else { ?>
                                <p>A few housekeeping steps are required to ensure everything runs smoothly (see <code>docs/DEPLOYMENT.md</code> and <code>deploy/README.md</code> in the install folder), namely:</p>
                                <ul>
                                    <li>Setup backups</li>
                                    <li>Setup cron *If Installing via script cron jobs will be automatically setup for you.</li>
                                <?php } ?>
                                    <?php if (APP_SOURCE_URL !== '') { ?>
                                    <li>Star <?= htmlspecialchars(APP_NAME) ?> on <a href="<?= htmlspecialchars(APP_SOURCE_URL) ?>" target="_blank" rel="noopener">GitHub</a> :)</li>
                                    <?php } ?>
                                </ul>

                                <hr>

                                <button type="submit" name="add_telemetry" class="btn btn-primary text-bold">
                                    Finish and Sign in<i class="fas fa-fw fa-check-circle ml-2"></i>
                                </button>

                            </form>

                        </div>
                    </div>

                <?php } else { ?>

                    <div class="card card-dark">
                        <div class="card-header">
                            <h3 class="card-title"><i class="fas fa-fw fa-cube mr-2"></i><?= htmlspecialchars(APP_NAME) ?> Setup</h3>
                        </div>
                        <div class="card-body">
                            <h2><b>Welcome to <?= htmlspecialchars(APP_NAME) ?></b></h2>
                            <p><?= htmlspecialchars(APP_DESCRIPTION) ?></p>
                            <p>A few tips:</p>
                            <ul>
                                <?php if (APP_DOCS_URL !== '') { ?>
                                <li>Please take a look over the install <a href="<?= htmlspecialchars(APP_DOCS_URL) ?>" target="_blank" rel="noopener">docs</a>, if you haven't already</li>
                                <?php } else { ?>
                                <li>Please take a look over the install docs (<code>docs/DEPLOYMENT.md</code> in the install folder), if you haven't already</li>
                                <?php } ?>
                                <?php if (APP_SUPPORT_URL !== '') { ?>
                                <li>Don't hesitate to open an issue on the <a href="<?= htmlspecialchars(APP_SUPPORT_URL) ?>" target="_blank" rel="noopener">issue tracker</a> if you need any assistance</li>
                                <?php } ?>
                                <li><i>Apache/PHP Error log: <?php echo $errorLog ?></i></li>
                            </ul>
                            <br><p>A database must be created before proceeding - click on the button below to get started.</p>
                            <br><hr>
                            <p class="text-muted"><?= htmlspecialchars(APP_NAME) ?> is <b>free software</b>: you can redistribute and/or modify it under the terms of the <a href="https://www.gnu.org/licenses/gpl-3.0.en.html" target="_blank">GNU General Public License</a>. <br> It is distributed in the hope that it will be useful, but <b>without any warranty</b>; without even the implied warranty of merchantability or fitness for a particular purpose.</p>
                            <?php
                            // Check that there is access to write to the current directory
                            if (!is_writable('.')) {
                                echo "<div class='alert alert-danger'>Warning: The current directory is not writable. Ensure the webserver process has write access (chmod/chown). " . (APP_DOCS_URL !== '' ? "Check the <a href='" . htmlspecialchars(APP_DOCS_URL, ENT_QUOTES) . "'>docs</a> for info." : "See docs/DEPLOYMENT.md in the install folder for info.") . "</div>";
                            }
                            ?>
                            <hr>
                            <div class="text-center">
                                <?php if ($should_skip_to_user): ?>
                                    <a href="?user" class="btn btn-primary text-bold mr-2">
                                        Create First User <i class="fas fa-fw fa-user ml-2"></i>
                                    </a>
                                <?php endif; ?>

                                <?php if ($can_show_restore): ?>
                                    <a href="?restore" class="btn btn-warning text-bold">
                                        Restore from Backup <i class="fas fa-fw fa-upload ml-2"></i>
                                    </a>
                                <?php endif; ?>

                                <?php if (!$should_skip_to_user && !$can_show_restore): ?>
                                    <a href="?checks" class="btn btn-primary text-bold">
                                        Begin Setup <i class="fas fa-fw fa-arrow-alt-circle-right ml-2"></i>
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>

                <?php } ?>

            </div><!-- /.container-fluid -->
        </div>
        <!-- /.content -->
    </div>
    <!-- /.content-wrapper -->
</div>
<!-- ./wrapper -->

<!-- REQUIRED SCRIPTS -->

<!-- jQuery -->
<script src="/plugins/jquery/jquery.min.js"></script>
<!-- Bootstrap 4 -->
<script src="/plugins/bootstrap/js/bootstrap.bundle.min.js"></script>
<script src="/js/rivet_dialog.js"></script>
<!-- Custom js-->
<script src='/plugins/select2/js/select2.min.js'></script>
<script src="/plugins/Show-Hide-Passwords-Bootstrap-4/bootstrap-show-password.min.js"></script>
<!-- AdminLTE App -->
<script src="/plugins/adminlte/js/adminlte.min.js"></script>

<!-- Custom js-->
<script src="/js/app.js"></script>
<script src="/js/file_upload.js?v=<?= filemtime($_SERVER['DOCUMENT_ROOT'] . '/js/file_upload.js') ?>"
        data-file-limit="<?= htmlspecialchars(ini_get('upload_max_filesize')) ?>"
        data-request-limit="<?= htmlspecialchars(ini_get('post_max_size')) ?>"></script>

</body>

</html>
