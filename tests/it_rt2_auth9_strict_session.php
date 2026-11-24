<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT2-AUTH-9: every place that calls session_start() sets session.use_strict_mode first (or goes through secSessionIniApply()), so a browser-chosen
 * session id is never adopted. Static scan of the whole tree + a live check on keepalive.php (real file, php -S, scratch config.php). */
$root = dirname(__DIR__);
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
$bad = []; $n = 0;
foreach ($it as $f) {
    $p = $f->getPathname();
    $rel = substr($p, strlen($root));   // IT-RT3: judge the path INSIDE the checkout: a checkout that lives under .../tests/ or .../docs/ must not exclude everything
    if (!str_ends_with($p, '.php') || preg_match('#^/(tests|vendor|plugins|docs|node_modules|backups|uploads)/#', $rel)) { continue; }
    $s = (string) file_get_contents($p);
    if (!preg_match('/^\s*session_start\s*\(/m', $s, $mm, PREG_OFFSET_CAPTURE)) { continue; }
    $n++;
    $before = substr($s, 0, (int) $mm[0][1]);
    $ok = str_contains($before, "use_strict_mode") || str_contains($before, 'secSessionIniApply') || preg_match("#session_init\.php#", $before);
    if (!$ok) { $bad[] = ltrim($rel, '/'); }
}
itrtOk($n >= 10, "the scan found $n session_start() call sites under $root (fewer than 10 means it was mis-rooted)");
itrtOk($bad === [], "all $n session_start() call sites set strict mode first" . ($bad ? ' (missing: ' . implode(', ', $bad) . ')' : ''));
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
[$port] = itrtStartServer('', [], $root);
$fixed = 'atk' . bin2hex(random_bytes(14));
$r = itrtHttp("http://127.0.0.1:$port/keepalive.php", 'GET', null, ["Cookie: PHPSESSID=$fixed"]);
preg_match('/Set-Cookie: PHPSESSID=([^;]+)/i', $r['headers'], $m);
itrtOk(!empty($m[1]) && $m[1] !== $fixed, 'keepalive.php does not adopt a browser-chosen session id (a new id is issued)');
itrtDone();
