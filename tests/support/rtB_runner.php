<?php
declare(strict_types=1);
require_once __DIR__ . '/test_bootstrap.php';
/*
 * IT-RT batch B: runs ONE agent/post handler file in its own process against the scratch DB with the real enforceClientAccess(),
 * sanitizeInput() and getFieldById() and stubbed side effects (CSRF, permission level, redirect, flash, audit log, notifications).
 * stdin = JSON {handler, get, post, user_id, is_admin}; stdout = one JSON line {outcome, flashes, logs, extra}.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$req = json_decode((string) stream_get_contents(STDIN), true);
$root = dirname(__DIR__, 2);
$n = (string) getenv('RIVETIT_TEST_DB_NAME');
if (!preg_match('/scratch/i', $n)) { fwrite(STDERR, "Refusing: not a scratch DB\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$mysqli = new mysqli('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $n);
$mysqli->set_charset('utf8mb4');
$mysqli->query("SET SESSION sql_mode = ''");
define('FROM_POST_HANDLER', true);
$session_user_id = (int) $req['user_id'];
$session_is_admin = (bool) $req['is_admin'];
$session_name = 'tester';
$session_ip = '127.0.0.1'; $session_user_agent = 'test'; $config_base_url = 'https://example.test';
$_SERVER['DOCUMENT_ROOT'] = $root . '/tests/support/rtB_docroot'; chdir($root . '/agent');
$_GET = $req['get'] ?? []; $_POST = $req['post'] ?? []; $_SERVER['HTTP_REFERER'] = '/back.php';
$GLOBALS['rt'] = ['flashes' => [], 'logs' => [], 'extra' => []];
function rt_emit(string $outcome): never { define('RT_DONE', 1); echo json_encode(['outcome' => $outcome] + $GLOBALS['rt']) . "\n"; exit(0); }
function validateCSRFToken($t) { return true; }
function enforceUserPermission($m, $l = 1) { return true; }
function flash_alert(string $m, string $t = 'success'): void { $GLOBALS['rt']['flashes'][] = [$t, strip_tags($m)]; }
function redirect($url = null, $permanent = false) { rt_emit($url && str_contains((string) $url, 'clients.php') ? 'denied' : 'redirect'); }
function logAction($type, $action, $desc, $client_id = 0, $entity_id = 0) { $GLOBALS['rt']['logs'][] = [$type, $action, (int) $client_id, (string) $desc]; }
function appNotify(...$a) { $GLOBALS['rt']['extra'][] = 'appNotify'; }
function itflow_render_denied($m = '') { rt_emit('denied'); }
$tok = token_get_all((string) file_get_contents($root . '/functions.php'));
$want = ['sanitizeInput', 'getFieldById', 'enforceClientAccess'];
for ($i = 0, $N = count($tok); $i < $N; $i++) {
    if (!is_array($tok[$i]) || $tok[$i][0] !== T_FUNCTION) { continue; }
    $j = $i + 1; while (is_array($tok[$j]) && $tok[$j][0] === T_WHITESPACE) { $j++; }
    if (!is_array($tok[$j]) || $tok[$j][0] !== T_STRING || !in_array($tok[$j][1], $want, true)) { continue; }
    $code = ''; $d = 0; $started = false;
    for ($k = $i; $k < $N; $k++) {
        $t = $tok[$k]; $txt = is_array($t) ? $t[1] : $t; $code .= $txt;
        if ($txt === '{' || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $d++; $started = true; }
        elseif ($txt === '}') { $d--; if ($started && $d === 0) { break; } }
    }
    eval($code);
}
foreach ((array) ($req['preload'] ?? []) as $pre) { require $root . '/' . $pre; }
register_shutdown_function(function () { if (!defined('RT_DONE')) { echo json_encode(['outcome' => 'fell-through'] + $GLOBALS['rt']) . "\n"; } });
require $root . '/' . $req['handler'];

rt_emit('completed');
