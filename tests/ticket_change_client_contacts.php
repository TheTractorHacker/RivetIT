<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * "Change TCK-n to another department": the New Contact select must never sit on "Loading..." forever.
 *   1. agent/js/ticket_change_client.js gives the contacts request a timeout, shows a retry row on failure/timeout, ignores
 *      stale responses, and its error path leaves "Loading..." (static checks, plus a node syntax check when node exists).
 *   2. agent/ajax.php frees the session lock before every model call (aiChat), so a slow AI request cannot queue this
 *      endpoint (and the modal itself) behind it. PHP's file session handler serialises requests per login.
 * No database needed:   php tests/ticket_change_client_contacts.php
 */
$root = dirname(__DIR__);
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail) { echo ($c ? 'PASS ' : 'FAIL ') . $m . "\n"; if (!$c) { $fail++; } };

$js = (string) file_get_contents("$root/agent/js/ticket_change_client.js");
$ok($js !== '', 'the contacts script exists');
$ok((bool) preg_match('/timeout:\s*LOAD_TIMEOUT_MS/', $js) && (bool) preg_match('/LOAD_TIMEOUT_MS\s*=\s*\d{4,5}\s*;/', $js), 'the request has a timeout');
$ok(preg_match('/error:\s*function[^{]*\{(.*?)\n            \}\n        \}\);/s', $js, $m) === 1, 'there is an error callback');
$err = $m[1] ?? '';
$ok(str_contains($err, '__retry') && str_contains($err, 'refreshSelect'), 'the error callback replaces "Loading..." with a retry row and refreshes the select');
$ok(str_contains($err, 'timeout'), 'a timeout gets its own wording');
$ok(str_contains($js, 'seq !== loadSeq'), 'a stale response cannot overwrite a newer one');
$ok(str_contains($js, "=== '__retry'") && substr_count($js, '__retry') >= 3, 'picking the retry row reloads, and it is cleared before the form submits');
$ok(!preg_match('/\$\.ajax\(\{(?:(?!timeout).)*?\}\);\s*\}\s*\/\/ Load contacts for the currently/s', $js), 'no ajax call without a timeout');
if (trim((string) shell_exec('command -v node')) !== '') {
    exec('node --check ' . escapeshellarg("$root/agent/js/ticket_change_client.js") . ' 2>&1', $out, $rc);
    $ok($rc === 0, 'the script parses (node --check)');
}

$ajax = file($root . '/agent/ajax.php');
$calls = 0; $bad = [];
foreach ($ajax as $i => $line) {
    if (preg_match('/^\s*\$ai\s*=\s*aiChat\(/', $line)) {
        $calls++;
        $window = implode('', array_slice($ajax, max(0, $i - 4), 4));
        if (!str_contains($window, 'session_write_close()')) { $bad[] = $i + 1; }
    }
}
$ok($calls >= 4, "agent/ajax.php has its model calls ($calls found)");
$ok($bad === [], 'every aiChat() call in agent/ajax.php is preceded by session_write_close()' . ($bad ? ' - missing at line ' . implode(', ', $bad) : ''));

echo $fail ? "\n$fail FAILED\n" : "\nall passed\n";
exit($fail ? 1 : 0);
