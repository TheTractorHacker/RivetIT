<?php
declare(strict_types=1);
require_once __DIR__ . '/dsF_lib.php';
/** Run one agent/post handler in a child process (tests/support/rtB_runner.php); returns its decoded JSON result. */
function rtB_run(string $handler, array $get, array $post, int $user_id, bool $is_admin = false, array $preload = []): array
{
    $root = dirname(__DIR__);
    $p = proc_open([PHP_BINARY, '-d', 'mysqli.default_socket=' . (getenv('RIVETIT_TEST_DB_SOCKET') ?: ini_get('mysqli.default_socket')), $root . '/tests/support/rtB_runner.php'],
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
