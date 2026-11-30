<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* RR4-4/5/6: per-message resolver budget, a stuck held message does not block the others (backoff, age cap), and a DKIM-key temperror is a
 * dns_error that a recheck resolves (x= judged against the received time). Needs a private scratch DB: DSC_SOCK DSC_DB (must contain 'scratch')
 * [DSC_USER=root]. Fake resolvers only, no network. */
$root = dirname(__DIR__);
$dbn = getenv('DSC_DB') ?: ''; if (!str_contains($dbn, 'scratch')) { fwrite(STDERR, "Refusing: scratch database required\n"); exit(2); }
mysqli_report(MYSQLI_REPORT_OFF);
$db = mysqli_connect(null, getenv('DSC_USER') ?: 'root', getenv('DSC_PASS') ?: '', $dbn, 0, getenv('DSC_SOCK') ?: null);
if (!$db) { fwrite(STDERR, "no db\n"); exit(2); }
foreach (['DnsResolver', 'RawHeaders', 'MailAuthentication', 'DkimVerifier', 'SpfChecker', 'SenderAuth', 'DnsErrorRecheck'] as $c) { require_once "$root/src/Mail/$c.php"; }
require_once "$root/src/Platform/PlatformSettings.php";
use ITFlow\Mail\{DkimVerifier, DnsErrorRecheck, DnsResolver, SenderAuth};
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };

/** Like SystemDnsResolver: a lookup budget per instance (null = temporary error once it is spent), plus names that always fail. */
final class BudgetDns implements DnsResolver {
    public int $used = 0;
    public function __construct(public array $txt, public array $fail = [], private int $budget = 1000) {}
    public function txt(string $n): ?array { if (++$this->used > $this->budget || in_array($n, $this->fail, true)) { return null; } return $this->txt[$n] ?? []; }
    public function addresses(string $n): ?array { return []; }
    public function mx(string $n): ?array { return []; }
}
foreach (['mail_requests', 'platform_settings'] as $t) { $db->query("DROP TABLE IF EXISTS $t"); }
$db->query("CREATE TABLE platform_settings (setting_key VARCHAR(60) PRIMARY KEY, setting_value TEXT)");
$db->query("CREATE TABLE mail_requests (mail_request_id INT AUTO_INCREMENT PRIMARY KEY, mail_request_from_email VARCHAR(200) NOT NULL, mail_request_eml_reference_name VARCHAR(255), mail_request_received_at DATETIME NULL, mail_request_created_at DATETIME NULL, mail_request_archived_at DATETIME NULL, mail_request_reason VARCHAR(30) NULL)");

$key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$pub = preg_replace('/-----[A-Z ]+-----|\s+/', '', openssl_pkey_get_details($key)['key']);
$sign = function (string $domain, string $extraTags = '') use ($key): string {
    $hdr = "From: John <john@$domain>\r\nTo: help@msp.test\r\nSubject: Printer\r\nDate: Mon, 16 Nov 2026 10:00:00 +0000\r\nMessage-ID: <a1@$domain>";
    $body = "Please help.\r\n";
    $bh = base64_encode(hash('sha256', DkimVerifier::canonBody($body, 'relaxed'), true));
    $tmpl = "DKIM-Signature: v=1; a=rsa-sha256; c=relaxed/relaxed; d=$domain; s=sel; h=from:to:subject:date; bh=$bh;$extraTags\r\n b=";
    [$hs] = DkimVerifier::splitMessage($hdr . "\r\n\r\nx");
    $data = ''; foreach (['from', 'to', 'subject', 'date'] as $n) { foreach ($hs as $h) { if ($h['name'] === $n) { $data .= DkimVerifier::canonHeader($h['raw'], 'relaxed') . "\r\n"; break; } } }
    openssl_sign($data . DkimVerifier::canonHeader($tmpl, 'relaxed'), $sig, $key, OPENSSL_ALGO_SHA256);
    return $tmpl . base64_encode($sig) . "\r\n" . $hdr . "\r\n\r\n" . $body;
};
$hold = sys_get_temp_dir() . '/rr4_hold_' . bin2hex(random_bytes(4));
$NOW = 1800000000;
$mk = function (string $from, string $raw, int $heldAt = 0, ?int $receivedAt = null) use ($db, $hold, $NOW): int {
    $f = bin2hex(random_bytes(6)) . '.eml';
    $created = gmdate('Y-m-d H:i:s', $heldAt ?: $NOW); $rec = gmdate('Y-m-d H:i:s', $receivedAt ?? ($heldAt ?: $NOW));
    $db->query("INSERT INTO mail_requests SET mail_request_from_email = '" . $db->real_escape_string($from) . "', mail_request_eml_reference_name = '$f', mail_request_reason = 'dns_error', mail_request_created_at = '$created', mail_request_received_at = '$rec'");
    $id = (int) $db->insert_id; mkdir("$hold/$id", 0700, true); file_put_contents("$hold/$id/$f", $raw);
    return $id;
};
$reason = fn (int $id) => $db->query("SELECT mail_request_reason FROM mail_requests WHERE mail_request_id = $id")->fetch_row()[0];
$state = function (int $id) use ($db): ?array { $r = $db->query("SELECT setting_value FROM platform_settings WHERE setting_key = 'mail_dnsre_$id'")->fetch_row(); return $r ? json_decode($r[0], true) : null; };
$reset = function () use ($db) { $db->query('DELETE FROM mail_requests'); $db->query('DELETE FROM platform_settings'); };
date_default_timezone_set('UTC');

// ---- RR4-4: a resolver (and so a lookup budget) per message
$zone = ['_dmarc.signed.test' => ['v=DMARC1; p=reject'], 'sel._domainkey.signed.test' => ["v=DKIM1; k=rsa; p=$pub"]];
$signed = $sign('signed.test');
$ids = []; for ($i = 0; $i < 60; $i++) { $ids[] = $mk('john@signed.test', $signed); }
$made = 0;
$factory = function () use ($zone, &$made) { $made++; return new BudgetDns($zone, [], 3); };   // 3 lookups: enough for one message, never for two
$r1 = DnsErrorRecheck::run($db, $factory, $hold, $NOW + 10);
$r2 = DnsErrorRecheck::run($db, $factory, $hold, $NOW + 20);
$released = (int) $db->query('SELECT COUNT(*) FROM mail_requests WHERE mail_request_reason IS NULL')->fetch_row()[0];
$ok($released === 60 && $r1['checked'] === 50 && $r2['checked'] === 10 && $made === 60, "60 held messages each got a full lookup budget and were released (released=$released, resolvers=$made)");
$reset(); for ($i = 0; $i < 60; $i++) { $mk('john@signed.test', $signed); }
$shared = new BudgetDns($zone, [], 3);   // the pre-fix wiring: ONE instance for the batch
DnsErrorRecheck::run($db, $shared, $hold, $NOW + 10);
$rel = (int) $db->query('SELECT COUNT(*) FROM mail_requests WHERE mail_request_reason IS NULL')->fetch_row()[0];
$ok($rel < 60, "control: one shared resolver runs the budget dry (only $rel of 60 released)");
$p = (string) file_get_contents("$root/cron/ticket_email_parser.php");
$ok(str_contains($p, 'DnsErrorRecheck::run($mysqli, static fn () => new \ITFlow\Mail\SystemDnsResolver())'), 'the cron passes a resolver FACTORY');

// ---- RR4-5: a stuck message does not block the others; backoff; age cap
$reset();
$zone2 = $zone + ['_dmarc.ok.test' => []];
$stuck = $mk('x@stuck.test', "From: x@stuck.test\r\nTo: h@msp.test\r\nSubject: s\r\n\r\nb\r\n");
$g = []; for ($i = 0; $i < 3; $i++) { $g[] = $mk('john@signed.test', $signed); }
$mkdns = fn () => new BudgetDns($zone2, ['_dmarc.stuck.test']);
$r = DnsErrorRecheck::run($db, $mkdns, $hold, $NOW + 100);
$ok($reason($g[0]) === null && $reason($g[2]) === null && $reason($stuck) === 'dns_error', 'the stuck row (oldest id) does not block the later ones: they are released');
$s = $state($stuck);
$ok($s !== null && $s['a'] === 1 && $s['next'] === $NOW + 100 + 300 && str_contains($s['d'], 'DMARC'), 'stuck row: attempts=1, next try in 300 s, last reason stored');
$r = DnsErrorRecheck::run($db, $mkdns, $hold, $NOW + 200);
$ok($r['checked'] === 0 && $r['skipped'] === 1, 'inside the backoff window the stuck row is skipped (no lookup)');
DnsErrorRecheck::run($db, $mkdns, $hold, $NOW + 401);
DnsErrorRecheck::run($db, $mkdns, $hold, $NOW + 401 + 600);
$s = $state($stuck);
$ok($s['a'] === 3 && $s['next'] === $NOW + 1001 + 1200, 'exponential backoff: 300, 600, 1200 s (attempts=' . $s['a'] . ')');
$ok(DnsErrorRecheck::backoff(1) === 300 && DnsErrorRecheck::backoff(30) === 21600, 'backoff is capped at 6 h');
// age cap
$old = $mk('x@stuck.test', "From: x@stuck.test\r\nTo: h@msp.test\r\nSubject: s\r\n\r\nb\r\n", $NOW - 8 * 86400);
$r = DnsErrorRecheck::run($db, $mkdns, $hold, $NOW + 5000);
$ok($reason($old) === 'dns_error_expired' && $r['expired'] === 1 && str_contains((string) ($state($old)['d'] ?? ''), 'DMARC'), 'a row still failing 7 days after it was held is given up on (dns_error_expired) and keeps its last DNS reason');
$ok($reason($stuck) === 'dns_error', 'a younger stuck row is still dns_error');
$r = DnsErrorRecheck::run($db, $mkdns, $hold, $NOW + 9000);
$ok($reason($old) === 'dns_error_expired' && $r['checked'] === 1, 'the expired row is no longer rechecked');
// a resolver outage stops a run after MAX_CONSECUTIVE_DOWN failures, and the NEXT run reaches the others
$reset();
$st = []; for ($i = 0; $i < 8; $i++) { $st[] = $mk('x@stuck.test', "From: x@stuck.test\r\nTo: h@msp.test\r\nSubject: s\r\n\r\nb\r\n"); }
$good = $mk('john@signed.test', $signed);
$r = DnsErrorRecheck::run($db, $mkdns, $hold, $NOW + 10);
$ok($r['checked'] === DnsErrorRecheck::MAX_CONSECUTIVE_DOWN && $reason($good) === 'dns_error', 'an outage stops one run after ' . DnsErrorRecheck::MAX_CONSECUTIVE_DOWN . ' consecutive failures');
DnsErrorRecheck::run($db, $mkdns, $hold, $NOW + 20);
$ok($reason($good) === null, 'the next run skips the backed-off rows and releases the good one');

// ---- RR4-6: partial outage: DMARC answers, the DKIM key does not
$reset();
$dns = new BudgetDns($zone, ['sel._domainkey.signed.test']);
$sa = new SenderAuth($dns);
$v = $sa->evaluate($signed, 'john@signed.test');
$ok($v === 'dns_error' && str_contains($sa->lastDetail()['detail'], 'DKIM key'), "p=reject, DKIM key lookup temperror, no other pass -> dns_error ($v)");
$unsignedReject = "From: CEO <ceo@signed.test>\r\nTo: help@msp.test\r\nSubject: wire\r\n\r\nhi\r\n";
$ok((new SenderAuth(new BudgetDns($zone, ['sel._domainkey.signed.test'])))->evaluate($unsignedReject, 'ceo@signed.test') === 'unauthenticated', 'control: unsigned mail from the p=reject domain is still unauthenticated');
$ok((new SenderAuth(new BudgetDns(['_dmarc.signed.test' => ['v=DMARC1; p=none']], ['sel._domainkey.signed.test'])))->evaluate($signed, 'john@signed.test') === 'none', 'p=none: a key temperror does not hold the mail');
$id = $mk('john@signed.test', $signed);
$r = DnsErrorRecheck::run($db, fn () => new BudgetDns($zone, ['sel._domainkey.signed.test']), $hold, $NOW + 10);
$ok($reason($id) === 'dns_error' && $r['still_down'], 'recheck while the key is still down: kept as dns_error');
$r = DnsErrorRecheck::run($db, fn () => new BudgetDns($zone), $hold, $NOW + 10 + 400);
$ok($reason($id) === null, 'key lookup recovered: the signature passes and the mail is released');
// x= expired during the outage
$exp = $sign('signed.test', ' t=1799990000; x=1800003600;');   // valid until NOW + 3600
$id = $mk('john@signed.test', $exp, $NOW, $NOW + 90000);       // SERVER arrival (created) inside the validity window; the sender's own Date header (received_at) is long after x= and must NOT matter (RR5-1)
$ok((new SenderAuth(new BudgetDns($zone)))->evaluate($exp, 'john@signed.test') === 'fail' || (new SenderAuth(new BudgetDns($zone)))->evaluate($exp, 'john@signed.test') === 'unauthenticated', 'control: judged at the real current time the signature is expired');
$real = (new SenderAuth(new BudgetDns($zone)))->evaluate($exp, 'john@signed.test', [], false, false, $NOW + 60);
$ok($real === 'pass', "judged at the received time the signature is valid ($real)");
$r = DnsErrorRecheck::run($db, fn () => new BudgetDns($zone), $hold, $NOW + 86400);   // recheck a day after the outage began
$ok($reason($id) === null, 'recheck after the x= time passed: released (expiry is judged against the SERVER arrival time, not the sender Date)');
$late = $mk('john@signed.test', $exp, $NOW + 7200, $NOW - 600);   // RR5-1: a REPLAYED genuine message: it reached the server AFTER x= but carries its old Date header from before x=
DnsErrorRecheck::run($db, fn () => new BudgetDns($zone), $hold, $NOW + 86400);
$ok($reason($late) === 'auth_failed', 'a signature that was already expired when the mail arrived still fails (auth_failed)');
$ok($reason($late) === 'auth_failed', 'RR5-1: a replayed message with an old Date header is judged at the server arrival time: still auth_failed, not released');

// ---- RR5-1b: backoff/attempt rows of requests that are no longer held are swept
$reset();
$a = $mk('ceo@signed.test', $unsignedReject); $b = $mk('ceo@signed.test', $unsignedReject);   // unsigned: a validly signed message would be released during the outage
DnsErrorRecheck::run($db, fn () => new BudgetDns($zone, ['_dmarc.signed.test']), $hold, $NOW + 10);   // both fail: state rows for $a and $b
$ok($state($a) !== null && $state($b) !== null, 'both held requests have a backoff state row after a failed run');
$db->query("UPDATE mail_requests SET mail_request_archived_at = NOW() WHERE mail_request_id = $a");   // archived by hand
$db->query("DELETE FROM mail_requests WHERE mail_request_id = $b");                                    // converted/removed
DnsErrorRecheck::run($db, fn () => new BudgetDns($zone), $hold, $NOW + 10 + 100000);
$ok($state($a) === null && $state($b) === null, 'state rows of archived/removed requests are deleted by the sweep');

foreach (['mail_requests', 'platform_settings'] as $t) { $db->query("DROP TABLE IF EXISTS $t"); }
exec('rm -rf ' . escapeshellarg($hold));
echo $f ? "$f FAILED\n" : "ALL PASS\n";
exit($f ? 1 : 0);
