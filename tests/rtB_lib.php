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
