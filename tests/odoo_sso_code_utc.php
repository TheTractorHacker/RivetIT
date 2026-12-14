<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-148 (static; no Odoo/PostgreSQL here): the SSO code redemption SQL compares and writes naive-UTC columns against UTC, never bare NOW(). */
$src = (string) file_get_contents(__DIR__ . '/../odoo_addons/rivetit_sso/controllers/main.py');
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$ok(!preg_match('/expires_at\s*>\s*NOW\(\)/', $src), 'expires_at is not compared with bare NOW()');
$ok(!preg_match('/consumed_at\s*=\s*NOW\(\)/', $src), 'consumed_at is not written with bare NOW()');
$ok(str_contains($src, "expires_at > (NOW() AT TIME ZONE 'UTC')") && str_contains($src, "consumed_at = (NOW() AT TIME ZONE 'UTC')"), 'both use NOW() AT TIME ZONE UTC');
exit($fails ? 1 : 0);
