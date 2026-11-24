<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT2 (IT-RMM-5): values printed into inline scripts and attributes go through jsonForScript(). No DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
dsF_load_function($root . '/functions.php', 'jsonForScript');
foreach (['<!--<script>', '</script><img src=x onerror=1>', "it's \"q\" & <b>", "\u{2028}x"] as $v) {
    $j = jsonForScript(['label' => $v]);
    dsF_ok(!preg_match('/[<>&\']/', $j) && strpos($j, '"label":"') !== false && json_decode($j, true)['label'] === $v, 'round-trips and has no raw < > & \' : ' . substr($j, 0, 50));
}
dsF_ok(jsonForScript(NAN) === 'null' || jsonForScript(NAN) === '0', 'an unencodable value never prints as false/empty');
dsF_ok(jsonForScript("bad\xB1utf8") !== '', 'invalid UTF-8 still yields valid JSON text');
// static: no inline-script json_encode( without the HEX flags is left in the page code
$bad = [];
foreach (['agent', 'client', 'admin', 'includes', 'guest'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $p = (string) $f;
        if (!str_ends_with($p, '.php') || str_contains($p, '/post/') || str_contains($p, '/ajax')) { continue; }
        foreach (explode("\n", (string) file_get_contents($p)) as $i => $line) {
            if (!str_contains($line, 'json_encode(') || str_contains($line, 'JSON_HEX_TAG')) { continue; }
            if (preg_match('/<\?(php)?\s*(echo\s*)?=?\s*json_encode\(|(<script|\bvar |\bconst |\blet |window\.).*json_encode\(/', $line)) { $bad[] = substr($p, strlen($root) + 1) . ':' . ($i + 1); }
        }
    }
}
dsF_ok($bad === [], 'no inline-script json_encode() without the HEX flags' . ($bad ? ': ' . implode(', ', array_slice($bad, 0, 8)) : ''));
dsF_done();
