<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/* Shared helpers for the IT-DS batch F regression tests. No DB and no network unless a test opts in. */
$GLOBALS['dsF_fails'] = 0;
function dsF_ok(bool $c, string $label): void { echo ($c ? 'PASS' : 'FAIL') . "  $label\n"; if (!$c) { $GLOBALS['dsF_fails']++; } }
function dsF_done(): never { echo $GLOBALS['dsF_fails'] === 0 ? "ALL PASS\n" : "FAILURES: {$GLOBALS['dsF_fails']}\n"; exit($GLOBALS['dsF_fails'] === 0 ? 0 : 1); }
/** Source text of one function in a file (so a test can run it without loading the whole app). */
function dsF_function_source(string $file, string $name): string
{
    // IT-RT5: token-based, so an apostrophe or brace inside a comment, string or heredoc cannot unbalance the extract
    $tokens = token_get_all((string) file_get_contents($file));
    $n = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        if (!is_array($tokens[$i]) || $tokens[$i][0] !== T_FUNCTION) { continue; }
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) { $j++; }
        if (!isset($tokens[$j]) || !is_array($tokens[$j]) || $tokens[$j][0] !== T_STRING || strcasecmp($tokens[$j][1], $name) !== 0) { continue; }
        $out = ''; $depth = 0; $seen = false;
        for ($k = $i; $k < $n; $k++) {
            $t = $tokens[$k];
            $out .= is_array($t) ? $t[1] : $t;
            if ($t === '{' || (is_array($t) && ($t[0] === T_CURLY_OPEN || $t[0] === T_DOLLAR_OPEN_CURLY_BRACES))) { $depth++; $seen = true; }
            elseif ($t === '}') { $depth--; if ($seen && $depth === 0) { return $out; } }
        }
        break;
    }
    throw new RuntimeException("function $name not found (or unterminated) in $file");
}
function dsF_load_function(string $file, string $name): void { if (!function_exists($name)) { eval(dsF_function_source($file, $name)); } }
/** Scratch DB connection from RIVETIT_TEST_DB_* env; refuses anything not named *scratch*. */
function dsF_db(): \mysqli
{
    $n = (string) getenv('RIVETIT_TEST_DB_NAME');
    if (!preg_match('/scratch/i', $n)) { fwrite(STDERR, "Refusing: RIVETIT_TEST_DB_NAME must contain 'scratch'\n"); exit(2); }
    mysqli_report(MYSQLI_REPORT_OFF);
    // IT-RT2 / IT-RT3: never fall back silently to the host's own MariaDB (it holds the live databases). A private server is chosen with
    // RIVETIT_TEST_DB_SOCK (a unix socket), RIVETIT_TEST_DB_HOST (+ RIVETIT_TEST_DB_PORT), or php -d mysqli.default_socket=...; the shared check
    // (tests/support/test_db_guard.php) compares sockets by inode and treats loopback:3306 as the host server. RIVETIT_TEST_ALLOW_HOST_DB=1 overrides.
    $sock = (string) (getenv('RIVETIT_TEST_DB_SOCK') ?: ini_get('mysqli.default_socket'));
    $host = (string) getenv('RIVETIT_TEST_DB_HOST');
    rivetitTestRequirePrivateDb($host, (string) getenv('RIVETIT_TEST_DB_SOCK'), $host !== '' ? (int) (getenv('RIVETIT_TEST_DB_PORT') ?: 3306) : null);
    $db = $host !== ''
        ? new mysqli($host, (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $n, (int) (getenv('RIVETIT_TEST_DB_PORT') ?: 3306))
        : new mysqli('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $n, 0, $sock !== '' ? $sock : null);
    if ($db->connect_errno) { fwrite(STDERR, "connect failed\n"); exit(2); }
    $db->set_charset('utf8mb4');
    $db->query("SET SESSION sql_mode = ''");   // seeding only: fixtures skip NOT NULL columns the code under test never reads
    return $db;
}
