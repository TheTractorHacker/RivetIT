<?php
// IT-RMM-5: every inline-script json_encode in the shared footer/alert/modal includes carries JSON_HEX_TAG (a hostname "<!--<script>" must not enter the script double-escaped state).
require_once __DIR__ . '/support/test_bootstrap.php';
$fail = 0;
foreach (['includes/footer.php', 'includes/modal_footer.php', 'includes/inc_alert_feedback.php', 'agent/files.php'] as $f) {
    $src = file_get_contents(__DIR__ . '/../' . $f);
    preg_match_all('/json_encode\(([^;]*?)\)\s*(?:\?>|;|\)\s*;)/', $src, $m);
    foreach (preg_split('/\R/', $src) as $n => $line) {
        if (strpos($line, 'json_encode') !== false && preg_match('/<\?(=|php echo)/', $line) && strpos($line, 'JSON_HEX_TAG') === false) {
            echo "FAIL $f:" . ($n + 1) . "\n"; $fail++;
        }
    }
}
$title = '<!--<script>';
$out = json_encode("$title - Asset", JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
if (stripos($out, '<!--') !== false || stripos($out, '<script') !== false) { echo "FAIL encoded title still has <!-- or <script: $out\n"; $fail++; }
if (json_decode($out) !== "$title - Asset") { echo "FAIL round trip\n"; $fail++; }
echo $fail ? "FAILED\n" : "ok\n";
exit($fail ? 1 : 0);
