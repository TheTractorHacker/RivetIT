<?php
declare(strict_types=1);
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT-IT-DELTA-11: a finished install (staff users exist) whose config.php carries no explicit $config_enable_setup line is not a live setup
 * wizard for a visitor without the first-user session: GET and every POST step are sent to the sign-in page, nothing is changed.
 * Real setup/index.php over php -S; config.php must point at a scratch DB and must not set $config_enable_setup. */
$root = dirname(__DIR__);
$cfg = (string) @file_get_contents("$root/config.php");
if (!str_contains($cfg, 'scratch') || str_contains($cfg, 'config_enable_setup')) { fwrite(STDERR, "Refusing: need a scratch config.php with no config_enable_setup line\n"); exit(2); }
$m = itrtDb();
$users = (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM users"))[0];
itrtOk($users > 0, "precondition: users exist ($users)");
$tzBefore = mysqli_fetch_row(mysqli_query($m, "SELECT config_timezone FROM settings WHERE company_id=1"))[0] ?? null;
[$port] = itrtStartServer('', [], $root);
$u = "http://127.0.0.1:$port/setup/index.php";
$g = itrtHttp($u);
itrtOk($g['code'] === 302 && stripos($g['headers'], 'Location: /login.php') !== false, 'GET without the first-user session goes to the sign-in page (HTTP ' . $g['code'] . ')');
foreach (['add_localization_settings' => 'locale=en_US&currency_code=USD&timezone=Pacific/Kiritimati', 'add_company_settings' => 'name=Evil', 'restore' => '1', 'add_telemetry' => '1', 'add_user' => 'name=x'] as $step => $extra) {
    $r = itrtHttp($u, 'POST', "$step=1&$extra");
    itrtOk($r['code'] === 302 && stripos($r['headers'], '/login.php') !== false, "cookie-less POST $step goes to the sign-in page (HTTP {$r['code']})");
}
$tzAfter = mysqli_fetch_row(mysqli_query($m, "SELECT config_timezone FROM settings WHERE company_id=1"))[0] ?? null;
itrtOk($tzBefore === $tzAfter && (int) mysqli_fetch_row(mysqli_query($m, "SELECT COUNT(*) FROM users"))[0] === $users, 'nothing changed in the database');
itrtDone();
