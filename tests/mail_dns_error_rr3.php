<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* RR3-3: a DNS error on _dmarc is its own held reason (dns_error), alerts the admins at most once an hour, and the mail cron re-checks the held
 * mail when DNS recovers (release or keep). Needs a private scratch DB: DSC_SOCK DSC_DB (must contain 'scratch') [DSC_USER=root]. */
$root = dirname(__DIR__);
$dbn = getenv('DSC_DB') ?: ''; if (!str_contains($dbn, 'scratch')) { fwrite(STDERR, "Refusing: scratch database required\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$db = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', $dbn, 0, getenv('DSC_SOCK') ?: null);
if (!$db) { fwrite(STDERR, "no db\n"); exit(2); }
foreach (['DnsResolver', 'RawHeaders', 'MailAuthentication', 'DkimVerifier', 'SpfChecker', 'SenderAuth', 'MailSettings', 'MailHealth', 'DnsErrorRecheck'] as $c) { require_once "$root/src/Mail/$c.php"; }
require_once "$root/src/Platform/PlatformSettings.php";
use ITFlow\Mail\{DkimVerifier, DnsErrorRecheck, DnsResolver, MailHealth};
use ITFlow\Platform\PlatformSettings;
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };

final class FakeDns implements DnsResolver {
    public array $txt = []; public array $fail = [];
    public function txt(string $n): ?array { return in_array($n, $this->fail, true) ? null : ($this->txt[$n] ?? []); }
    public function addresses(string $n): ?array { return []; }
    public function mx(string $n): ?array { return []; }
}
foreach (['mail_requests', 'platform_settings', 'mail_alerts', 'settings', 'users', 'user_roles'] as $t) { $db->query("DROP TABLE IF EXISTS $t"); }
$db->query("CREATE TABLE platform_settings (setting_key VARCHAR(60) PRIMARY KEY, setting_value TEXT)");
$db->query("CREATE TABLE mail_requests (mail_request_id INT AUTO_INCREMENT PRIMARY KEY, mail_request_from_email VARCHAR(200) NOT NULL, mail_request_eml_reference_name VARCHAR(255), mail_request_received_at DATETIME NULL, mail_request_created_at DATETIME NULL, mail_request_archived_at DATETIME NULL, mail_request_reason VARCHAR(30) NULL)");
$db->query("CREATE TABLE mail_alerts (alert_key VARCHAR(120) PRIMARY KEY, alert_last_sent_at DATETIME NOT NULL, alert_last_detail VARCHAR(500), alert_count INT NOT NULL DEFAULT 1)");
$db->query("CREATE TABLE settings (company_id INT PRIMARY KEY, config_mail_from_email VARCHAR(100), config_mail_from_name VARCHAR(100), config_ticket_from_email VARCHAR(100), config_ticket_from_name VARCHAR(100))");
$db->query("INSERT INTO settings (company_id) VALUES (1)");
$db->query("CREATE TABLE users (user_id INT PRIMARY KEY, user_email VARCHAR(100), user_role_id INT, user_status INT, user_archived_at DATETIME NULL)");
$db->query("CREATE TABLE user_roles (role_id INT PRIMARY KEY, role_is_admin INT)");

// real signed fixture
$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$pub = preg_replace('/-----[A-Z ]+-----|\s+/', '', openssl_pkey_get_details($key)['key']);
$hdr = "From: John <john@signed.test>\r\nTo: help@msp.test\r\nSubject: Printer\r\nDate: Mon, 16 Nov 2026 10:00:00 +0000\r\nMessage-ID: <a1@signed.test>";
$body = "Please help.\r\n";
$bh = base64_encode(hash('sha256', DkimVerifier::canonBody($body, 'relaxed'), true));
$tmpl = "DKIM-Signature: v=1; a=rsa-sha256; c=relaxed/relaxed; d=signed.test; s=sel; h=from:to:subject:date; bh=$bh;\r\n b=";
[$hs] = DkimVerifier::splitMessage($hdr . "\r\n\r\nx");
$data = ''; foreach (['from', 'to', 'subject', 'date'] as $n) { foreach ($hs as $h) { if ($h['name'] === $n) { $data .= DkimVerifier::canonHeader($h['raw'], 'relaxed') . "\r\n"; break; } } }
openssl_sign($data . DkimVerifier::canonHeader($tmpl, 'relaxed'), $sig, $key, OPENSSL_ALGO_SHA256);
$signed = $tmpl . base64_encode($sig) . "\r\n" . $hdr . "\r\n\r\n" . $body;
$unsigned = "From: CEO <ceo@enforced.test>\r\nTo: help@msp.test\r\nSubject: wire\r\n\r\nhi\r\n";
$plain = "From: a@nopolicy.test\r\nTo: help@msp.test\r\nSubject: hi\r\n\r\nhi\r\n";

$hold = sys_get_temp_dir() . '/rr3_hold_' . bin2hex(random_bytes(4));
$mk = function (string $from, string $raw) use ($db, $hold): int {
    $f = bin2hex(random_bytes(6)) . '.eml';
    $db->query("INSERT INTO mail_requests SET mail_request_from_email = '" . $db->real_escape_string($from) . "', mail_request_eml_reference_name = '$f', mail_request_reason = 'dns_error'");
    $id = (int) $db->insert_id; mkdir("$hold/$id", 0700, true); file_put_contents("$hold/$id/$f", $raw);
    return $id;
};
$a = $mk('john@signed.test', $signed); $b = $mk('ceo@enforced.test', $unsigned); $c = $mk('a@nopolicy.test', $plain);
$reason = fn (int $id) => $db->query("SELECT mail_request_reason FROM mail_requests WHERE mail_request_id = $id")->fetch_row()[0];

$dns = new FakeDns();
$dns->txt['sel._domainkey.signed.test'] = ["v=DKIM1; k=rsa; p=$pub"];
$dns->txt['_dmarc.enforced.test'] = ['v=DMARC1; p=reject'];
$dns->fail = ['_dmarc.signed.test', '_dmarc.enforced.test', '_dmarc.nopolicy.test'];   // resolver outage
$r = DnsErrorRecheck::run($db, fn () => $dns, $hold);
$ok($r['still_down'] === true && $reason($a) === null, 'DNS down: a message whose own DKIM signature validates is released even so (DMARC is not needed for a pass)');
$ok($reason($b) === 'dns_error' && $reason($c) === 'dns_error' && $r['checked'] === 3, 'DNS down: the rest stay dns_error (each is checked, none blocks another; RR4-5) (checked=' . $r['checked'] . ')');
$dns->fail = [];   // DNS recovers
$r = DnsErrorRecheck::run($db, fn () => $dns, $hold, time() + 7200);   // past the per-row backoff
$ok($r['still_down'] === false && $r['checked'] === 2, 'DNS recovered: the two remaining are re-checked');
$ok($reason($b) === 'unauthenticated', 'unsigned mail from the p=reject domain is KEPT, now with its true reason (unauthenticated)');
$ok($reason($c) === null, 'mail from a domain without a DMARC policy is released');
$ok(DnsErrorRecheck::run($db, fn () => $dns, $hold, time() + 7200)['checked'] === 0, 'nothing left with dns_error: the next run does nothing');
// opt-out of the alert flood: once an hour
$sent = 0; MailHealth::$notifier = function () use (&$sent) { $sent++; }; MailHealth::$mailer = function () {};
MailHealth::alert($db, 'sender_auth_dns_error', 'Sender verification DNS errors', 'x', '/admin/mail_requests.php', 1);
MailHealth::alert($db, 'sender_auth_dns_error', 'Sender verification DNS errors', 'x', '/admin/mail_requests.php', 1);
$ok($sent === 1, 'DNS-error alert is sent once within the hour (rate limited)');
$db->query("UPDATE mail_alerts SET alert_last_sent_at = NOW() - INTERVAL 2 HOUR");
MailHealth::alert($db, 'sender_auth_dns_error', 'Sender verification DNS errors', 'x', '/admin/mail_requests.php', 1);
$ok($sent === 2, '... and again after the hour');
// wiring
$p = (string) file_get_contents("$root/cron/ticket_email_parser.php");
$ok(str_contains($p, "'dns_error' => 'dns_error'") && str_contains($p, "'sender_auth_dns_error'") && str_contains($p, 'DnsErrorRecheck::run'), 'parser: dns_error is its own hold reason, alerts, and the cron re-checks');
$ok(str_contains((string) file_get_contents("$root/admin/mail_requests.php"), "'dns_error'"), 'Mail requests page labels dns_error (not "possibly spoofed")');

foreach (['mail_requests', 'platform_settings', 'mail_alerts', 'settings', 'users', 'user_roles'] as $t) { $db->query("DROP TABLE IF EXISTS $t"); }
exec('rm -rf ' . escapeshellarg($hold));
exit($f ? 1 : 0);
