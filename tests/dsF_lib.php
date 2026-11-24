<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/* Shared helpers for the IT-DS batch F regression tests. No DB and no network unless a test opts in. */
$GLOBALS['dsF_fails'] = 0;
function dsF_ok(bool $c, string $label): void { echo ($c ? 'PASS' : 'FAIL') . "  $label\n"; if (!$c) { $GLOBALS['dsF_fails']++; } }
function dsF_done(): never { echo $GLOBALS['dsF_fails'] === 0 ? "ALL PASS\n" : "FAILURES: {$GLOBALS['dsF_fails']}\n"; exit($GLOBALS['dsF_fails'] === 0 ? 0 : 1); }
/** Source text of one top-level function in a file (so a test can run it without loading the whole app). */
function dsF_function_source(string $file, string $name): string
{
    $src = (string) file_get_contents($file);
    if (!preg_match('/^function\s+' . preg_quote($name, '/') . '\s*\(/m', $src, $m, PREG_OFFSET_CAPTURE)) { throw new RuntimeException("function $name not found in $file"); }
    $start = $m[0][1];
    $open = strpos($src, '{', $start);
    $depth = 0; $len = strlen($src);
    for ($i = $open; $i < $len; $i++) {
        $c = $src[$i];
        if ($c === '{') { $depth++; } elseif ($c === '}') { $depth--; if ($depth === 0) { return substr($src, $start, $i - $start + 1); } }
        elseif ($c === '"' || $c === "'") { $q = $c; for ($i++; $i < $len && $src[$i] !== $q; $i++) { if ($src[$i] === '\\') { $i++; } } }
    }
    throw new RuntimeException("unterminated function $name");
}
function dsF_load_function(string $file, string $name): void { if (!function_exists($name)) { eval(dsF_function_source($file, $name)); } }
/** Scratch DB connection from RIVETIT_TEST_DB_* env; refuses anything not named *scratch*. */
function dsF_db(): \mysqli
{
    $n = (string) getenv('RIVETIT_TEST_DB_NAME');
    if (!preg_match('/scratch/i', $n)) { fwrite(STDERR, "Refusing: RIVETIT_TEST_DB_NAME must contain 'scratch'\n"); exit(2); }
    mysqli_report(MYSQLI_REPORT_OFF);
    // IT-RT2: never fall back silently to the host's own MariaDB socket (it holds the live databases). A private server is chosen with
    // RIVETIT_TEST_DB_SOCK (a unix socket), RIVETIT_TEST_DB_HOST (+ RIVETIT_TEST_DB_PORT), or php -d mysqli.default_socket=...; using the host's
    // default socket needs RIVETIT_TEST_ALLOW_HOST_DB=1 said out loud.
    $sock = (string) (getenv('RIVETIT_TEST_DB_SOCK') ?: ini_get('mysqli.default_socket'));
    $host = (string) getenv('RIVETIT_TEST_DB_HOST');
    if ($host === '' && ($sock === '' || $sock === '/run/mysqld/mysqld.sock' || $sock === '/var/run/mysqld/mysqld.sock') && getenv('RIVETIT_TEST_ALLOW_HOST_DB') !== '1') {
        fwrite(STDERR, "Refusing: no private test database server. Set RIVETIT_TEST_DB_SOCK (or RIVETIT_TEST_DB_HOST/_PORT), or RIVETIT_TEST_ALLOW_HOST_DB=1 to use the host's MariaDB.\n");
        exit(2);
    }
    $db = $host !== ''
        ? new mysqli($host, (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $n, (int) (getenv('RIVETIT_TEST_DB_PORT') ?: 3306))
        : new mysqli('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $n, 0, $sock !== '' ? $sock : null);
    if ($db->connect_errno) { fwrite(STDERR, "connect failed\n"); exit(2); }
    $db->set_charset('utf8mb4');
    $db->query("SET SESSION sql_mode = ''");   // seeding only: fixtures skip NOT NULL columns the code under test never reads
    return $db;
}
