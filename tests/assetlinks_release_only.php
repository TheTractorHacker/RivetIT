<?php
require_once __DIR__ . '/support/test_bootstrap.php';
/* .well-known/assetlinks.json lets the listed Android apps open this site's links and use its saved passwords: no debug build may be listed. */
$entries = json_decode((string) file_get_contents(dirname(__DIR__) . '/.well-known/assetlinks.json'), true);
$debugKey = '38:7E:CB:6E:EB:E3:0B:61:44:D3:87:72:41:4C:44:B8:4B:8D:9E:8A:23:DC:B1:84:1C:8B:79:E9:4D:17:30:F4';   // the debug keystore kept in the app repositories
$fails = 0;
$ok = static function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; $fails += $c ? 0 : 1; };
$want = [['com.foleyit.itflow.internal', ['F9:09:69:22:D6:D2:04:C5:E7:BE:A5:D8:32:30:DB:2B:06:03:6E:44:5B:BE:E7:A9:CF:41:4B:9B:69:C5:E4:E6']]];   // the released RivetIT app
$have = array_map(static fn ($e): array => [(string) ($e['target']['package_name'] ?? ''), array_map('strtoupper', (array) ($e['target']['sha256_cert_fingerprints'] ?? []))], is_array($entries) ? $entries : []);
$ok($have === $want, 'exactly the released RivetIT app is listed');
$ok(!str_contains(strtoupper((string) json_encode($entries)), $debugKey), 'nothing is signed with the debug key');
exit($fails === 0 ? 0 : 1);
