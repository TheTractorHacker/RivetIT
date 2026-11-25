<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT12 lane A: portal password reset with Redis down. 60 POSTs with invented e-mails from ONE address: the per-account counter is charged only while the address budget
 * (20) allows, so the local slot file holds about 21 counters, not 61 (the reviewer's fill vector); another address's reset is untouched. Real client/login_reset.php, scratch DB. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$base = getenv('RIVETIT_RL_LOCAL_DIR') ?: '';
if ($base === '' || !is_dir($base)) { fwrite(STDERR, "SKIP: RIVETIT_RL_LOCAL_DIR not set\n"); exit(77); }
$m = itrtDb();
mysqli_query($m, "INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
mysqli_query($m, "UPDATE settings SET config_timezone = 'UTC', config_proxy_hops = 1, config_smtp_host = 'smtp.r12.test', config_client_portal_enable = 1 WHERE company_id = 1");
foreach ((array) glob($base . '/rivetit-rl-*/*') as $f) { if (is_file($f)) { @unlink($f); } }
[$web] = itrtStartServer('', ['RIVETIT_REDIS_PORT' => '1', 'RIVETIT_RL_LOCAL_DIR' => $base], $root);
$post = fn(string $ip, string $email) => itrtHttp("http://127.0.0.1:$web/client/login_reset.php", 'POST', http_build_query(['password_reset_email_request' => 1, 'email' => $email]), ["X-Forwarded-For: $ip"]);
for ($i = 0; $i < 60; $i++) { $post('203.0.113.77', "nobody$i@r12.test"); }
$used = function () use ($base): int {
    $fs = array_values(array_filter((array) glob($base . '/rivetit-rl-*/slots4.rl'), 'is_file'));
    if (!$fs) { return -1; }
    $buf = (string) file_get_contents($fs[0]); $n = 0;
    for ($s = 0; $s < RIVET_RL_LOCAL_SLICES + 2; $s++) {
        for ($i = 0; $i < RIVET_RL_LOCAL_SLOTS; $i++) {
            $rec = substr($buf, RIVET_RL_LOCAL_HEADER + $s * RIVET_RL_LOCAL_SLICE_BYTES + $i * 32, 32);
            if (strlen($rec) === 32 && substr($rec, 16, 4) !== "\0\0\0\0") { $n++; }
        }
    }
    return $n;
};
require_once $root . '/includes/redis_guards.php';
$n = $used();
itrtOk($n >= 15 && $n <= 25, "A1: 60 POSTs with invented e-mails from one address hold $n local counters (the address counter plus the 20 the address budget allowed; it was 61)");
$r = $post('198.51.100.23', 'someone@r12.test');
itrtOk($r['code'] === 200 || $r['code'] === 302, 'A2: another address is answered normally (' . $r['code'] . ')');
$src = (string) file_get_contents($root . '/client/login_reset.php');
itrtOk(str_contains($src, "\$reset_ip_ok && rivetRateLimit('portal_reset:acct:'"), 'A3 (static): the account counter is charged only after the address counter allowed');
foreach ((array) glob($base . '/rivetit-rl-*/*') as $f) { if (is_file($f)) { @unlink($f); } }
itrtDone();
