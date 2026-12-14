<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/*
 * IT-DS-57 / 59 / 60 / 138(source) / 140(source) / 141(source) / 142 / 143 / 178 / 32(source): includes/ defects that need no database,
 * plus source-order guards where a full run needs external services. Run: php tests/ds_d2_includes_misc.php
 */
date_default_timezone_set('America/Chicago');
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };

// ---- IT-DS-57: one-pass mail template rendering ----
require $root . '/includes/mail_templates.php';
$out = mailTemplateApplyPlaceholders('<p>{ticket_details}</p><b>{ticket_number}</b>', [
    'ticket_details' => 'Run: Write-Host ("{0} files" -f $n); set {ticket_number} and see {portal_link} and {anything}',
    'ticket_number'  => 'TCK-7',
    'portal_link'    => 'https://h/guest?url_key=SECRET',
]);
$ok(str_contains($out, '("{0} files" -f $n)'), 'IT-DS-57 {0} inside ticket content is kept');
$ok(str_contains($out, 'set {ticket_number} and see {portal_link} and {anything}'), 'IT-DS-57 known placeholders in content are not expanded');
$ok(str_contains($out, '<b>TCK-7</b>') && !str_contains($out, 'SECRET'), 'IT-DS-57 real placeholders in the template still render');

// ---- IT-DS-59: payroll week buckets across the autumn DST change (America/Chicago) ----
require $root . '/includes/payroll_functions.php';
$b = payrollGetWeekBuckets('2026-10-19', '2026-11-15');
$ok($b === [
    ['start' => '2026-10-19', 'end' => '2026-10-25'], ['start' => '2026-10-26', 'end' => '2026-11-01'],
    ['start' => '2026-11-02', 'end' => '2026-11-08'], ['start' => '2026-11-09', 'end' => '2026-11-15'],
], 'IT-DS-59 fall-back period has four consecutive weeks covering every day');
$b = payrollGetWeekBuckets('2026-10-26', '2026-11-08');
$ok(count($b) === 2 && $b[1] === ['start' => '2026-11-02', 'end' => '2026-11-08'], 'IT-DS-59 second DST period');
$b = payrollGetWeekBuckets('2026-03-02', '2026-03-29');
$ok(count($b) === 4 && $b[3]['end'] === '2026-03-29', 'IT-DS-59 spring period unchanged');
$ok(payrollGetWeekBuckets('2026-11-05', '2026-11-01') === [] && payrollGetWeekBuckets('nope', '2026-11-01') === [], 'IT-DS-59 bad input gives no buckets');
$b = payrollGetWeekBuckets('2026-11-03', '2026-11-05');
$ok($b === [['start' => '2026-11-03', 'end' => '2026-11-05']], 'IT-DS-59 partial week');

// ---- IT-DS-60: WebAuthn sign count may not be reset to 0 ----
require $root . '/includes/webauthn.php';
$config_base_url = 'rp.example.test'; $config_https_only = 1;
$key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
$pem = openssl_pkey_get_details($key)['key'];
$assert = function (int $newCount, int $stored) use ($key, $pem): string {
    $challenge = random_bytes(16);
    $cd = json_encode(['type' => 'webauthn.get', 'challenge' => wa_b64u_encode($challenge), 'origin' => 'https://rp.example.test']);
    $ad = hash('sha256', 'rp.example.test', true) . chr(0x05) . pack('N', $newCount);
    openssl_sign($ad . hash('sha256', $cd, true), $sig, $key, OPENSSL_ALGO_SHA256);
    try {
        return (string) wa_verify_assertion('id', wa_b64u_encode($cd), wa_b64u_encode($ad), wa_b64u_encode($sig), $pem, $stored, wa_b64u_encode($challenge));
    } catch (RuntimeException $e) {
        return 'ERR:' . $e->getMessage();
    }
};
$ok($assert(0, 5) !== '0' && str_starts_with($assert(0, 5), 'ERR:'), 'IT-DS-60 stored 5, presented 0 is rejected');
$ok(str_starts_with($assert(5, 5), 'ERR:'), 'IT-DS-60 equal count rejected');
$ok($assert(6, 5) === '6', 'IT-DS-60 increasing count accepted');
$ok($assert(0, 0) === '0', 'IT-DS-60 authenticators that never count (0,0) still work');
$ok($assert(1, 0) === '1', 'IT-DS-60 first positive count accepted');

// ---- IT-DS-178: CSP carries base-uri and object-src ----
$hdr = file_get_contents($root . '/includes/header.php');
$ok(str_contains($hdr, "base-uri 'self'") && str_contains($hdr, "object-src 'none'"), 'IT-DS-178 CSP has base-uri and object-src');

// ---- IT-DS-141: Linux self-update upload comes after the Windows files and the MSI ----
$bh = file_get_contents($root . '/includes/rmm_build_host.php');
$posLinux = strpos($bh, "['os' => 'linux', 'activate'");
$posMsi = strpos($bh, 'uploadMsiTemplate(');
$posWin = strpos($bh, "'rivetit-agent-windows-amd64.exe' => 'amd64'");
$ok($posLinux !== false && $posLinux > $posMsi && $posMsi > $posWin, 'IT-DS-141 Linux uploadBinary runs after the Windows exes and the MSI');

// ---- IT-DS-140: auto-publish refuses a changed repository ----
$ab = file_get_contents($root . '/includes/rmm_agent_build.php');
$ok((bool) preg_match('/build_repo.{0,200}rivetAgentFeedRepo.{0,400}auto_state = \'failed\'/s', $ab), 'IT-DS-140 auto-publish compares build_repo with the configured repository');

// ---- IT-DS-32: outtake PDF replies are customer-visible types only ----
$ot = file_get_contents($root . '/includes/outtake_functions.php');
$ok((bool) preg_match("/ticket_reply_type IN \\('Public', 'Client'\\)/", $ot), 'IT-DS-32 outtake PDF replies filtered to Public/Client');

echo $fails === 0 ? "ALL PASS\n" : "$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
