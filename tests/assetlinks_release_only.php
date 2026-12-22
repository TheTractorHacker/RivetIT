<?php
require_once __DIR__ . '/support/test_bootstrap.php';
/* .well-known/assetlinks.json lets the listed Android apps open this site's links and use its saved passwords: no debug build may be listed. */
$entries = json_decode((string) file_get_contents(dirname(__DIR__) . '/.well-known/assetlinks.json'), true);
$debugKey = '38:7E:CB:6E:EB:E3:0B:61:44:D3:87:72:41:4C:44:B8:4B:8D:9E:8A:23:DC:B1:84:1C:8B:79:E9:4D:17:30:F4';   // the debug keystore kept in the app repositories
$fails = 0;
$ok = static function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; $fails += $c ? 0 : 1; };
$ok(is_array($entries) && $entries !== [], 'the file is valid JSON with entries');
foreach ((array) $entries as $entry) {
    $name = (string) ($entry['target']['package_name'] ?? '');
    $prints = array_map('strtoupper', (array) ($entry['target']['sha256_cert_fingerprints'] ?? []));
    $ok(!in_array($debugKey, $prints, true), "$name is not signed with the debug key");
    $ok(!preg_match('/\.(beta|debug|dev)$/', $name), "$name is not a debug or beta package");
}
exit($fails === 0 ? 0 : 1);
