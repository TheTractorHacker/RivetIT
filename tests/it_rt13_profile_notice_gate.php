<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT13 lane D: the three account-security notices in agent/user/post/profile.php (e-mail changed, password changed, 2FA disabled) are queued when the install has a mail
 * HOST *or* an OAuth PROVIDER (Google / Microsoft 365 keep the host empty), and the company name in the un-escaped body is escaped like every other value in it.
 * Source-level check of the handler (a runtime harness for profile.php does not exist). */
require __DIR__ . '/dsF_lib.php';
$src = (string) file_get_contents(dirname(__DIR__) . '/agent/user/post/profile.php');
preg_match_all('/if \(\(?!empty\(\$config_smtp_host\)([^\n]*)\{/', $src, $m);
dsF_ok(count($m[0]) === 3, '1a: three notice gates found (' . count($m[0]) . ')');
$withProvider = preg_match_all('/if \(\(?!empty\(\$config_smtp_host\) \|\| !empty\(\$config_smtp_provider\)/', $src);
dsF_ok($withProvider === 3, "1b: every gate counts the OAuth provider as well as the host ($withProvider of 3)");
dsF_ok(substr_count($src, "\$session_company_name = sanitizeInput(\$session_company_name);") === 3, '1c: the company name is escaped before the body is built and un-escaped');
dsF_ok(substr_count($src, 'if (!empty($config_smtp_host) && ') === 0 && substr_count($src, 'if (!empty($config_smtp_host)){') === 0, '1d: no host-only gate is left');
dsF_done();
