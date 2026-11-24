<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/dsF_lib.php';
/** Run one agent/post handler in a child process (tests/support/rtB_runner.php); returns its decoded JSON result. */
function rtB_run(string $handler, array $get, array $post, int $user_id, bool $is_admin = false, array $preload = []): array
{
    $root = dirname(__DIR__);
    // IT-RT4 (#91): the child connects to this socket; it must be a private one, never the host's (the old name RIVETIT_TEST_DB_SOCKET is still read)
    $sock = (string) (getenv('RIVETIT_TEST_DB_SOCK') ?: getenv('RIVETIT_TEST_DB_SOCKET') ?: ini_get('mysqli.default_socket'));
    rivetitTestRequirePrivateDb('', $sock);
    $p = proc_open([PHP_BINARY, '-d', 'mysqli.default_socket=' . $sock, $root . '/tests/support/rtB_runner.php'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root, null);
    fwrite($pipes[0], json_encode(compact('handler', 'get', 'post', 'user_id', 'is_admin', 'preload'))); fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); $err = stream_get_contents($pipes[2]); proc_close($p);
    $lines = array_filter(explode("\n", trim($out)));
    $last = json_decode((string) end($lines), true);
    if (!is_array($last)) { return ['outcome' => 'crash', 'raw' => $out . $err]; }
    return $last;
}
/** Load named top-level functions from a PHP file by token (robust against apostrophes in comments). */
function rtB_load_functions(string $file, array $names): void
{
    $tok = token_get_all((string) file_get_contents($file));
    for ($i = 0, $N = count($tok); $i < $N; $i++) {
        if (!is_array($tok[$i]) || $tok[$i][0] !== T_FUNCTION) { continue; }
        $j = $i + 1; while (is_array($tok[$j]) && $tok[$j][0] === T_WHITESPACE) { $j++; }
        if (!is_array($tok[$j]) || $tok[$j][0] !== T_STRING || !in_array($tok[$j][1], $names, true) || function_exists($tok[$j][1])) { continue; }
        $code = ''; $d = 0; $started = false;
        for ($k = $i; $k < $N; $k++) {
            $t = $tok[$k]; $txt = is_array($t) ? $t[1] : $t; $code .= $txt;
            if ($txt === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $d++; $started = true; }
            elseif ($txt === '}') { $d--; if ($started && $d === 0) { break; } }
        }
        eval($code);
    }
}
/** Source of the `if (isset($_POST['x'])) { ... }` / `if (isset($_GET['x'])) { ... }` block of a handler file, by token-aware brace matching. */
function rtB_handler_block(string $file, string $needle): string
{
    $src = (string) file_get_contents($file);
    $a = strpos($src, $needle);
    if ($a === false) { throw new RuntimeException("handler $needle not found"); }
    $open = strpos($src, '{', $a);
    $tok = token_get_all('<?php ' . substr($src, $open)); $d = 0; $out = '';
    foreach ($tok as $t) {
        $txt = is_array($t) ? $t[1] : $t;
        if ($txt === '<?php ') { continue; }
        $out .= $txt;
        if ($txt === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $d++; } elseif ($txt === '}') { $d--; if ($d === 0) { break; } }
    }
    return substr($src, $a, $open - $a) . $out;
}
/** Run PHP statements in a child process against the scratch DB ($mysqli, stubbed CSRF/permission); returns [exit-code, stdout, http status]. */
function rtB_run_code(string $code, array $post = [], array $get = [], array $vars = []): array
{
    $tmp = tempnam(sys_get_temp_dir(), 'rtb') . '.php';
    $pre = '<?php require_once ' . var_export(__DIR__ . '/support/test_bootstrap.php', true) . ';'
        . 'mysqli_report(MYSQLI_REPORT_OFF); $mysqli = new mysqli("localhost", getenv("RIVETIT_TEST_DB_USER"), getenv("RIVETIT_TEST_DB_PASS"), getenv("RIVETIT_TEST_DB_NAME"));'
        . 'if (!preg_match("/scratch/i", (string) getenv("RIVETIT_TEST_DB_NAME"))) { exit(2); }'
        . 'function validateCSRFToken($t) {} function enforceUserPermission($m, $l = 1) {} function sanitizeInput($i) { global $mysqli; return mysqli_real_escape_string($mysqli, trim(strip_tags((string) $i))); }'
        . '$_POST = ' . var_export($post, true) . '; $_GET = ' . var_export($get, true) . ';';
    foreach ($vars as $k => $v) { $pre .= '$' . $k . ' = ' . var_export($v, true) . ';'; }
    file_put_contents($tmp, $pre . $code . "\necho 'RT-FELL-THROUGH';");
    $p = proc_open([PHP_BINARY, '-d', 'mysqli.default_socket=' . (getenv('RIVETIT_TEST_DB_SOCKET') ?: ini_get('mysqli.default_socket')), $tmp], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]); $rc = proc_close($p); @unlink($tmp);
    return [$rc, $out];
}
