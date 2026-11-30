<?php

declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)

// IT-DS-58: modal sources must not echo stored/user text raw, and the script-token stamper must not stamp scripts with network markers.
// Run: php tests/modal_raw_echo_ds58.php   (no database needed)

$root = dirname(__DIR__);
$fail = 0;
$ok = function (bool $c, string $m, string $d = '') use (&$fail): void {
    echo ($c ? 'PASS ' : 'FAIL ') . $m . ($c ? '' : "  [$d]") . "\n";
    if (!$c) { $fail++; }
};

require_once $root . '/includes/modal_script_token.php';

// ---- 1. the sinks this fix closed, one by one -------------------------------------------------------------------------
$src = static fn (string $p): string => (string) file_get_contents($root . '/' . $p);
$ok(!preg_match('/\$canned_response_message\s*=\s*\$row\[/', $src('admin/modals/canned_response/canned_response_edit.php')), 'canned_response_edit: message is entity-encoded before the <textarea>');
$ok(str_contains($src('admin/modals/canned_response/canned_response_edit.php'), "\$canned_response_message = nullable_htmlentities(\$row['canned_response_message'])"), 'canned_response_edit uses nullable_htmlentities');
foreach (['agent/modals/domain/domain_edit.php', 'agent/modals/software/software_edit.php'] as $f) {
    $ok(!preg_match('/\$vendor_name\s*=\s*\$row\[/', $src($f)), "$f: vendor_name is escaped");
}
foreach (['suggest_start', 'suggest_end'] as $v) {
    $ok(!preg_match('/\$' . $v . '\s*=\s*sanitizeInput\(/', $src('admin/modals/payroll_period/payroll_period_add.php')), "payroll_period_add: $v (a GET value) is HTML-escaped, not only SQL-escaped");
}
foreach (['agent/modals/vendor/vendor_details.php', 'agent/modals/network_drive/network_drive_details.php'] as $f) {
    $ok(!preg_match('/=\s*sanitizeInput\(\$row\[/', $src($f)), "$f: values shown in the dialog use nullable_htmlentities");
}

// ---- 2. generic rules over every modal file ----------------------------------------------------------------------------
$files = [];
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach ($it as $f) {
    $p = $f->getPathname();
    if (substr($p, -4) === '.php' && str_contains($p, '/modals/') && !str_contains($p, '/vendor/') && !str_contains($p, '/tests/')) {
        $files[] = $p;
    }
}
$ok(count($files) > 200, 'scanned the modal tree', (string) count($files));

$badJson = [];
$badTextarea = [];
$badRowVar = [];
foreach ($files as $p) {
    $s = (string) file_get_contents($p);
    $rel = substr($p, strlen($root) + 1);
    // (a) json_encode printed inside an inline <script> must use the JSON_HEX flags so a stored "</script>" cannot end the script
    if (preg_match_all('#<script\b[^>]*>(.*?)</script>#is', $s, $blocks)) {
        foreach ($blocks[1] as $b) {
            if (preg_match_all('/(?:<\?=|echo)\s*json_encode\(([^;]*?)\)\s*(?:\?>|;)/', $b, $je)) {
                foreach ($je[1] as $args) {
                    if (!str_contains($args, 'JSON_HEX_TAG')) { $badJson[] = $rel . ': json_encode(' . trim($args) . ')'; }
                }
            }
        }
    }
    // (b) a <textarea> body that prints a variable must not print a raw $row[...] copy of it
    $lines = explode("\n", $s);
    $rawVars = [];
    foreach ($lines as $i => $l) {
        if (preg_match('/^\s*\$(\w+)\s*=\s*\$row\[[\'"][a-z_]+[\'"]\]\s*;\s*(?:\/\/.*)?$/i', $l, $m)) {
            $rawVars[$m[1]] = $i + 1;
        } elseif (preg_match('/^\s*\$(\w+)\s*=/', $l, $m)) {
            unset($rawVars[$m[1]]);
        }
        if (preg_match('#<textarea\b[^>]*>\s*<\?(?:=|php\s+echo)\s*\$(\w+)#', $l, $m) && isset($rawVars[$m[1]])) {
            $badTextarea[] = $rel . ':' . ($i + 1);
        }
        // (c) a name variable that is a raw row copy printed between tags
        if (preg_match_all('#>\s*<\?(?:=|php\s+echo)\s*\$(\w*name\w*)\s*;?\s*\?>#', $l, $mm)) {
            foreach ($mm[1] as $v) {
                if (isset($rawVars[$v])) { $badRowVar[] = $rel . ':' . ($i + 1) . ' $' . $v; }
            }
        }
    }
}
$ok($badJson === [], 'json_encode inside inline <script> uses JSON_HEX_TAG', implode('; ', $badJson));
$ok($badTextarea === [], 'no <textarea> prints an unescaped $row copy', implode('; ', $badTextarea));
$ok($badRowVar === [], 'no *_name variable assigned raw from $row is echoed into HTML', implode('; ', $badRowVar));

// ---- 3. the stamper ------------------------------------------------------------------------------------------------------
$tok = str_repeat('b', 32);
$stamp = static fn (string $html, string $script = '/admin/modals/canned_response/canned_response_edit.php'): string => json_decode(rivet_modal_stamp_scripts(json_encode(['content' => $html]), $tok, $script), true)['content'];
$c = $stamp('<div>x</div><script>window.csrfToken = "z";</script>');
$ok(str_contains($c, 'data-modal-script="' . $tok . '"'), 'a plain template script is stamped');
$c = $stamp('</textarea><script>fetch("/admin/post.php",{method:"POST"})</script>');
$ok(!str_contains($c, 'data-modal-script'), 'an injected script that calls fetch() is not stamped', $c);
foreach (['XMLHttpRequest' => 'new XMLHttpRequest()', 'jQuery.post' => 'jQuery.post("/x")', '$.ajax' => '$.ajax({})', 'document.cookie' => 'x=document.cookie', 'eval' => 'eval("1")', 'new Function' => 'new Function("1")()', 'import()' => 'import("/x.js")', 'location=' => 'location="//evil"', 'sendBeacon' => 'navigator.sendBeacon("/x")', 'window.open' => 'window.open("//x")'] as $n => $code) {
    $ok(!str_contains($stamp("<script>$code</script>"), 'data-modal-script'), "marker refused: $n");
}
$ok(str_contains($stamp('<script>var f = function (a) { return a; };</script>'), 'data-modal-script'), 'the word "function (" is not mistaken for Function()');
$ok(str_contains($stamp('<script>if (a == location.hash) {}</script>'), 'data-modal-script'), '"location.hash" comparison is not refused');
$ok(str_contains($stamp('<script>$.ajax({});</script>', '/agent/modals/ticket/ticket_summary.php'), 'data-modal-script'), 'an allow-listed template may call the network');
$ok(!str_contains($stamp('<script data-modal-script="evil">fetch(1)</script>'), 'evil'), 'a data-modal-script supplied by the content is removed');
$ok(!str_contains($stamp('<script>fetch(1)'), 'data-modal-script'), 'an unterminated script with a marker is refused');
$ok(rivet_modal_stamp_scripts('not json', $tok) === 'not json', 'non-modal output untouched');

echo $fail === 0 ? "\nALL PASS\n" : "\n$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
