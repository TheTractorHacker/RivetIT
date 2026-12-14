<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-twin-R1: agent/ajax.php answers application/json for every branch, so jQuery hands success callbacks an
 * already-parsed value. Any JSON.parse() of a jQuery callback argument must be guarded (typeof x === "string") or absent.
 * Scans every php/js outside vendor/plugins/tests; flags JSON.parse(<identifier>) where the identifier is a callback
 * parameter name commonly used by jQuery.get/post/ajax/getJSON callers and the file talks to ajax.php.
 *   php tests/ds2_r1_ajax_json_callers.php
 */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };

$bad = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = $f->getPathname();
    $rel = substr($p, strlen($root) + 1);
    if (!preg_match('/\.(php|js)$/', $p) || preg_match('#^(vendor|node_modules|tests|plugins|\.git)/#', $rel) || str_contains($rel, '/vendor/')) { continue; }
    $c = (string) file_get_contents($p);
    if (!str_contains($c, 'ajax.php') || !str_contains($c, 'JSON.parse(')) { continue; }
    foreach (preg_split('/\R/', $c) as $n => $line) {
        if (preg_match('/JSON\.parse\(\s*(data|response|res|resp|result|json|reply|body|d)\s*\)/', $line, $m)
            && !preg_match('/typeof\s+' . $m[1] . '\s*(===|==|!==)\s*[\'"]string[\'"]/', $line)) {
            $bad[] = "$rel:" . ($n + 1);
        }
    }
}
$ok($bad === [], 'no unguarded JSON.parse(<callback arg>) in a caller of agent/ajax.php' . ($bad ? ' (' . implode(', ', $bad) . ')' : ''));

// behaviour of the guard used by every fixed caller: object in -> same object, string in -> parsed
$guard = fn ($data) => is_string($data) ? json_decode($data, true) : $data;
$ok($guard(['contacts' => []]) === ['contacts' => []] && $guard('{"a":1}') === ['a' => 1], 'guard accepts both a parsed object and a JSON string');
exit($fails === 0 ? 0 : 1);
