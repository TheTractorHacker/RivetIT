<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-twin-R22 / R23 in RivetIT: self-service-only changes (password, 2FA off, sign-in e-mail, and now "require MFA" off) are refused in the
 * admin user editor for the signed-in administrator; the GET disable_2fa / delete_passkey handlers of Admin > Users refuse the own account.
 * RivetIT has no password re-auth on creating/promoting administrators (the MSP DS-121 control was never ported), so there is nothing to bypass (R22).
 * Static.
 */
$src = (string) file_get_contents(dirname(__DIR__) . '/admin/post/users.php');
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$self = substr($src, (int) strpos($src, 'Self-service-only changes'), 1800);
foreach (['$new_password !== ', "\$_POST['2fa'] === 'disable'", '$own_force_mfa_off', '$own_email_now'] as $needle) {
    $ok(str_contains($self, $needle), "self edit refused when it changes: $needle");
}
$ok(str_contains($self, '$own_force_mfa_now === 1 && intval($_POST[\'force_mfa\'] ?? 0) !== 1'), 'turning the own "require MFA" policy off is a self-service-only change (R23)');
$d2 = substr($src, (int) strpos($src, "isset(\$_GET['disable_2fa'])"), 600);
$ok(str_contains($d2, '$user_id === intval($session_user_id)') && str_contains($d2, 'Manage your own two-factor'), 'GET disable_2fa refuses the own account (R23)');
$dp = substr($src, (int) strpos($src, "isset(\$_GET['delete_passkey'])"), 600);
$ok(str_contains($dp, '$user_id === intval($session_user_id)') && str_contains($dp, 'Manage your own passkeys'), 'GET delete_passkey refuses the own account (R23)');
exit($fails === 0 ? 0 : 1);
