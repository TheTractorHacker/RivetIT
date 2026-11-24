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
dsF_ok(json_decode(jsonForScript("bad\xB1utf8"), true) === "bad\u{FFFD}utf8", 'invalid UTF-8 is substituted with U+FFFD, not dropped to null (IT-RT3, callers that pass JSON_INVALID_UTF8_SUBSTITUTE)');
dsF_ok(jsonForScript("é<", JSON_UNESCAPED_UNICODE) === '"é\u003C"', 'an extra flags argument is honoured and the HEX flags stay on');
foreach (['agent/training_item_analysis.php', 'agent/training_revision_compare.php'] as $f) {
    dsF_ok(preg_match('/jsonForScript\(.*?JSON_INVALID_UTF8_SUBSTITUTE\)/s', (string) file_get_contents("$root/$f")) === 1, "$f passes its flags to a jsonForScript() that accepts them");
}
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
// IT-RT3 (IT-RMM-5 residual, agent/calendar.php): a raw json_encode() result kept in a variable and printed into a page that has an inline script
// is the same defect one step removed (the scan above only sees json_encode( on the echo line itself). Flag a variable assigned from a
// json_encode( without the HEX flags and used later on a line that neither escapes it for HTML nor returns it.
$bad2 = [];
foreach (['agent', 'client', 'admin', 'includes', 'guest'] as $dir) {
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("$root/$dir", FilesystemIterator::SKIP_DOTS));
    foreach ($it as $f) {
        $p = (string) $f;
        if (!str_ends_with($p, '.php') || str_contains($p, '/post/') || str_contains($p, '/ajax')) { continue; }
        $src = (string) file_get_contents($p);
        if (!str_contains($src, '<script') || str_contains($src, 'application/json')) { continue; }
        $lines = explode("\n", $src); $vars = [];
        foreach ($lines as $i => $line) {
            if (preg_match('/(\$\w+)\s*=\s*(?:\(string\)\s*)?json_encode\(/', $line, $m) && !str_contains($line, 'JSON_HEX_TAG') && !str_contains($line, 'jsonForScript')) { $vars[$m[1]] = $i; }
        }
        foreach ($vars as $v => $at) {
            foreach ($lines as $i => $line) {
                if ($i <= $at || !preg_match('/' . preg_quote($v, '/') . '\b/', $line)) { continue; }
                if (preg_match('/htmlspecialchars|\$h\(|rivetCsH|ENT_QUOTES|nullable_htmlentities|rmmH|json_decode|^\s*return\b/', $line)) { continue; }
                $bad2[] = substr($p, strlen($root) + 1) . ":$v@" . ($i + 1); break;
            }
        }
    }
}
dsF_ok($bad2 === [], 'no raw json_encode() result kept in a variable and echoed into a page script' . ($bad2 ? ': ' . implode(', ', array_slice($bad2, 0, 8)) : ''));
$cal = (string) file_get_contents($root . '/agent/calendar.php');
dsF_ok(!str_contains($cal, 'json_encode('), 'agent/calendar.php builds every event value with jsonForScript()');
dsF_done();
