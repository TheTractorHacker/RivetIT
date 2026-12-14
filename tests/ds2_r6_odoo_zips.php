<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-148: the shipped rivetit_sso zips carry the current main.py and the manifest version in their names. */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
preg_match("/'version': '([0-9.]+)'/", (string) file_get_contents("$root/odoo_addons/rivetit_sso/__manifest__.py"), $m);
$v = $m[1] ?? '';
$ok($v !== '', "manifest version $v");
$srcMain = (string) file_get_contents("$root/odoo_addons/rivetit_sso/controllers/main.py");
foreach ([19, 20] as $series) {
    $zipPath = "$root/odoo_addons/rivetit_sso-$series.0.$v.zip";
    $ok(is_file($zipPath), "rivetit_sso-$series.0.$v.zip exists");
    $z = new ZipArchive();
    if ($z->open($zipPath) === true) {
        $ok($z->getFromName('rivetit_sso/controllers/main.py') === $srcMain, "$series: zip main.py equals the source");
        $ok(str_contains((string) $z->getFromName('rivetit_sso/__manifest__.py'), "'version': '$v'"), "$series: zip manifest carries $v");
    }
}
foreach (glob("$root/odoo_addons/rivetit_sso-*.zip") ?: [] as $f) {
    $ok(str_contains($f, ".$v.zip"), basename($f) . ' matches the manifest version (no stale zip)');
}
$doc = (string) file_get_contents("$root/docs/ODOO_PORTAL_SSO.md");
$ok(!str_contains($doc, '1.1.0.zip') && str_contains($doc, "19.0.$v.zip"), 'docs name the current zips');
exit($fails === 0 ? 0 : 1);
