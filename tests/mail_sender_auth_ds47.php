<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-47: real DKIM (signed fixtures made here with openssl_sign), SPF and DMARC-driven verdicts through a fake resolver. No DB, no network. */
$root = dirname(__DIR__);
foreach (['DnsResolver', 'RawHeaders', 'MailAuthentication', 'DkimVerifier', 'SpfChecker', 'SenderAuth'] as $c) { require_once "$root/src/Mail/$c.php"; }
use ITFlow\Mail\{DkimVerifier, DnsResolver, SenderAuth, SpfChecker};

$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };

class FakeDns implements DnsResolver {
    public array $txt = []; public array $a = []; public array $mx = []; public array $fail = []; public int $queries = 0;
    public function txt(string $n): ?array { $this->queries++; return in_array($n, $this->fail, true) ? null : ($this->txt[$n] ?? []); }
    public function addresses(string $n): ?array { $this->queries++; return in_array($n, $this->fail, true) ? null : ($this->a[$n] ?? []); }
    public function mx(string $n): ?array { $this->queries++; return in_array($n, $this->fail, true) ? null : ($this->mx[$n] ?? []); }
}

// ---- key + signer -----------------------------------------------------------------------------------------------------------------
$res = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$det = openssl_pkey_get_details($res);
$pubB64 = base64_encode((string) base64_decode(preg_replace('/-----[A-Z ]+-----|\s+/', '', $det['key']) ?? ''));
$res2 = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
$det2 = openssl_pkey_get_details($res2);
$pub2B64 = preg_replace('/-----[A-Z ]+-----|\s+/', '', $det2['key']);

function dkimSign(string $headerBlock, string $body, $privKey, string $d, string $s, string $c, array $signed = ['from', 'to', 'subject', 'date'], string $extra = ''): string {
    [$hc, $bc] = explode('/', $c);
    $bh = base64_encode(hash('sha256', DkimVerifier::canonBody(str_replace("\n", "\r\n", str_replace("\r\n", "\n", $body)), $bc), true));
    $tmpl = "DKIM-Signature: v=1; a=rsa-sha256; c=$c; d=$d; s=$s; h=" . implode(':', $signed) . "; bh=$bh;$extra\r\n b=";
    [$hdrs] = DkimVerifier::splitMessage($headerBlock . "\r\n\r\nx");
    $data = ''; $used = [];
    foreach ($signed as $n) { for ($i = count($hdrs) - 1; $i >= 0; $i--) { if ($hdrs[$i]['name'] === $n && !isset($used[$i])) { $used[$i] = 1; $data .= DkimVerifier::canonHeader($hdrs[$i]['raw'], $hc) . "\r\n"; break; } } }
    $data .= DkimVerifier::canonHeader($tmpl, $hc);
    openssl_sign($data, $sig, $privKey, OPENSSL_ALGO_SHA256);
    return $tmpl . base64_encode($sig);
}

$hdr = "From: John Doe <john@example.com>\r\nTo: help@msp.test\r\nSubject: Printer   is  on fire\r\nDate: Mon, 16 Nov 2026 10:00:00 +0000\r\nMessage-ID: <a1@example.com>";
$body = "Hello  there \r\n\r\nPlease help.\t\r\nThanks\r\n\r\n\r\n";
$dns = new FakeDns();
$dns->txt['sel._domainkey.example.com'] = ["v=DKIM1; k=rsa; p=$pubB64"];
$v = new DkimVerifier($dns);

foreach (['relaxed/relaxed', 'simple/simple', 'relaxed/simple', 'simple/relaxed'] as $c) {
    $sig = dkimSign($hdr, $body, $res, 'example.com', 'sel', $c);
    $msg = $sig . "\r\n" . $hdr . "\r\n\r\n" . $body;
    $r = $v->verify($msg);
    $ok(count($r) === 1 && $r[0]['result'] === 'pass', "DKIM $c verifies a freshly signed message (" . ($r[0]['reason'] ?? '?') . ')');
}
$sig = dkimSign($hdr, $body, $res, 'example.com', 'sel', 'relaxed/relaxed');
$good = $sig . "\r\n" . $hdr . "\r\n\r\n" . $body;
$ok($v->verify(str_replace('Printer', 'Scanner', $good))[0]['result'] === 'fail', 'changed signed header -> header hash fails');
$r = $v->verify(str_replace('Please help.', 'Send money.', $good));
$ok($r[0]['result'] === 'fail' && str_contains($r[0]['reason'], 'body hash'), 'changed body -> body hash fails');
$ok($v->verify(str_replace("\r\n", "\n", $good))[0]['result'] === 'pass', 'bare-LF transport copy still verifies (normalised to CRLF)');
$ok($v->verify(str_replace('Subject: Printer   is  on fire', "Subject: Printer is\r\n on fire", $good))[0]['result'] === 'pass', 'relaxed: re-folded / re-spaced header still verifies');
// signature by another key (attacker's own key, victim's selector)
$evil = dkimSign($hdr, $body, $res2, 'example.com', 'sel', 'relaxed/relaxed') . "\r\n" . $hdr . "\r\n\r\n" . $body;
$ok($v->verify($evil)[0]['result'] === 'fail', 'signed with a key that is not the published one -> fail');
// From not signed
$nofrom = dkimSign($hdr, $body, $res, 'example.com', 'sel', 'relaxed/relaxed', ['to', 'subject']) . "\r\n" . $hdr . "\r\n\r\n" . $body;
$ok($v->verify($nofrom)[0]['result'] === 'fail', 'signature that does not cover From is not accepted');
// RR2-4: an unsigned second From / Subject added ABOVE a genuinely signed message must not verify (RFC 6376 8.15)
$ok($v->verify("From: CEO <ceo@example.com>\r\n" . $good)[0]['result'] === 'fail', 'RR2-4: extra unsigned From above a signed message -> fail');
$ok($v->verify($good . '')[0]['result'] === 'pass', 'RR2-4: the untouched message still passes');
$ok($v->verify("Subject: [TCK-123] re\r\n" . $good)[0]['result'] === 'fail', 'RR2-4: extra Subject above a signed message -> fail (Subject is in h=)');
$ok($v->verify("X-Other: 1\r\nReceived: from a by b\r\n" . $good)[0]['result'] === 'pass', 'RR2-4: unrelated added headers (Received, X-*) are fine');
$ok((new SenderAuth($dns))->evaluate("From: CEO <ceo@example.com>\r\n" . $good, 'ceo@example.com') !== 'pass', 'RR2-4: SenderAuth does not treat the replayed message as a pass for the forged top From (unverified on this p=none/no-DMARC domain, never pass)');
// l=, expiry, sha1, revoked key, small key, dns failure
$ok($v->verify(dkimSign($hdr, $body, $res, 'example.com', 'sel', 'relaxed/relaxed', ['from'], ' l=5;') . "\r\n" . $hdr . "\r\n\r\n" . $body)[0]['result'] === 'neutral', 'l= signatures are not trusted');
$ok($v->verify(dkimSign($hdr, $body, $res, 'example.com', 'sel', 'relaxed/relaxed', ['from'], ' x=1000;') . "\r\n" . $hdr . "\r\n\r\n" . $body)[0]['result'] === 'fail', 'expired signature -> fail');
$ok($v->verify(str_replace('rsa-sha256', 'rsa-sha1', $good))[0]['result'] === 'neutral', 'rsa-sha1 is never a pass');
$d2 = new FakeDns(); $d2->txt['sel._domainkey.example.com'] = ['v=DKIM1; p='];
$ok((new DkimVerifier($d2))->verify($good)[0]['result'] === 'fail', 'revoked key (empty p=) -> fail');
$small = openssl_pkey_new(['private_key_bits' => 512]);
if ($small !== false) {
    $d3 = new FakeDns(); $sd = openssl_pkey_get_details($small); $d3->txt['sel._domainkey.example.com'] = ['v=DKIM1; p=' . preg_replace('/-----[A-Z ]+-----|\s+/', '', $sd['key'])];
    $ok((new DkimVerifier($d3))->verify(dkimSign($hdr, $body, $small, 'example.com', 'sel', 'relaxed/relaxed') . "\r\n" . $hdr . "\r\n\r\n" . $body)[0]['result'] === 'fail', 'a 512-bit key is refused');
}
$d4 = new FakeDns(); $d4->fail = ['sel._domainkey.example.com'];
$ok((new DkimVerifier($d4))->verify($good)[0]['result'] === 'temperror', 'DNS failure is a temperror, not a pass');
$ok($v->verify(str_repeat('a', DkimVerifier::MAX_MESSAGE_BYTES + 1)) === [], 'oversized messages are not verified');
$many = ''; for ($i = 0; $i < 6; $i++) { $many .= $sig . "\r\n"; }
$ok(count($v->verify($many . $hdr . "\r\n\r\n" . $body)) === DkimVerifier::MAX_SIGNATURES, 'at most ' . DkimVerifier::MAX_SIGNATURES . ' signatures are checked');

// ---- SPF -----------------------------------------------------------------------------------------------------------------------------
$s = new FakeDns();
$s->txt['example.com'] = ['v=spf1 ip4:203.0.113.0/24 ip6:2001:db8::/32 a mx include:_spf.mail.test -all'];
$s->a['example.com'] = ['198.51.100.7']; $s->mx['example.com'] = ['mx1.example.com']; $s->a['mx1.example.com'] = ['198.51.100.20'];
$s->txt['_spf.mail.test'] = ['v=spf1 ip4:192.0.2.0/28 ~all'];
$spf = fn (string $ip, string $dom = 'example.com') => (new SpfChecker($s))->check($ip, $dom);
$ok($spf('203.0.113.55') === 'pass', 'SPF ip4 cidr pass');
$ok($spf('2001:db8:1::5') === 'pass', 'SPF ip6 cidr pass');
$ok($spf('198.51.100.7') === 'pass', 'SPF a mechanism');
$ok($spf('198.51.100.20') === 'pass', 'SPF mx mechanism');
$ok($spf('192.0.2.9') === 'pass', 'SPF include (matching inner term passes the outer term)');
$ok($spf('192.0.2.200') === 'fail', 'SPF include with only an inner ~all does not match -> falls to outer -all');
$ok($spf('8.8.8.8') === 'fail', 'SPF -all');
$ok($spf('8.8.8.8', 'nospf.test') === 'none', 'SPF none when no record');
$ok($spf('::ffff:203.0.113.5') === 'pass', 'IPv4-mapped IPv6 matches the ip4 term');
$s->txt['loop.test'] = ['v=spf1 include:loop.test -all'];
$ok((new SpfChecker($s))->check('8.8.8.8', 'loop.test') === 'permerror', 'include loop is a permerror (lookup cap), not an endless recursion');
$chain = ''; for ($i = 1; $i <= 12; $i++) { $chain .= " include:i$i.test"; $s->txt["i$i.test"] = ['v=spf1 ip4:10.9.9.' . $i . ' -all']; }
$s->txt['many.test'] = ['v=spf1' . $chain . ' -all'];
$ok((new SpfChecker($s))->check('8.8.8.8', 'many.test') === 'permerror', 'more than 10 DNS-querying terms -> permerror');
$s->txt['two.test'] = ['v=spf1 -all', 'v=spf1 +all'];
$ok((new SpfChecker($s))->check('8.8.8.8', 'two.test') === 'permerror', 'two SPF records -> permerror');
$s->txt['soft.test'] = ['v=spf1 ~all']; $s->txt['red.test'] = ['v=spf1 redirect=soft.test'];
$ok((new SpfChecker($s))->check('8.8.8.8', 'red.test') === 'softfail', 'redirect= follows the other domain');
$s->fail = ['tmp.test']; $s->txt['tmp2.test'] = ['v=spf1 include:tmp.test -all'];
$ok((new SpfChecker($s))->check('8.8.8.8', 'tmp2.test') === 'temperror', 'DNS failure inside an include -> temperror');
$s->fail = [];

// ---- verdicts -----------------------------------------------------------------------------------------------------------------------
$dm = new FakeDns();
$dm->txt['sel._domainkey.example.com'] = ["v=DKIM1; k=rsa; p=$pubB64"];
$dm->txt['_dmarc.example.com'] = ['v=DMARC1; p=reject'];
$eval = fn (string $raw, string $from = 'john@example.com', array $ids = [], bool $mx = false, ?FakeDns $d = null) => (new SenderAuth($d ?? $dm))->evaluate($raw, $from, $ids, $mx);

$ok($eval($good) === 'pass', 'verdict: valid aligned DKIM -> pass');
$forged = "From: John <john@example.com>\r\nTo: help@msp.test\r\nSubject: wire money\r\n\r\nhi\r\n";
$ok($eval($forged) === 'unauthenticated', 'verdict: unsigned mail from a DMARC p=reject domain -> unauthenticated (held)');
$ok($eval(str_replace('Please help.', 'Send money.', $good)) === 'fail', 'verdict: tampered signed mail from a p=reject domain -> fail (held as auth_failed)');
$ok($eval($forged, 'john@other.test') === 'none', 'verdict: a domain without DMARC keeps the old behaviour');
$dm->txt['_dmarc.relaxed.test'] = ['v=DMARC1; p=none'];
$ok($eval("From: a@relaxed.test\r\n\r\nx", 'a@relaxed.test') === 'none', 'verdict: DMARC p=none does not hold mail');
$dm->txt['_dmarc.quar.test'] = ['v=DMARC1; p=none; sp=quarantine'];
$ok($eval("From: a@sub.quar.test\r\n\r\nx", 'a@sub.quar.test') === 'unauthenticated', 'verdict: sub-domain mail uses the parent record sp= policy');
// a signature for ANOTHER domain does not authenticate the From
$otherSig = dkimSign($hdr, $body, $res, 'evil.test', 'sel', 'relaxed/relaxed');
$dm->txt['sel._domainkey.evil.test'] = ["v=DKIM1; p=$pubB64"];
$ok($eval($otherSig . "\r\n" . $hdr . "\r\n\r\n" . $body) === 'unauthenticated', 'verdict: valid DKIM for a different, unaligned domain is not a pass');
// Authentication-Results: only trusted authserv-id may grant a pass
$ar = fn (string $id, string $res) => "Authentication-Results: $id; $res\r\n" . $forged;
$ok($eval($ar('mx.msp.test', 'dmarc=pass header.from=example.com; dkim=pass header.d=example.com'), 'john@example.com', ['mx.msp.test']) === 'pass', 'verdict: trusted authserv-id Authentication-Results pass -> pass');
$ok($eval($ar('evil.test', 'dmarc=pass header.from=example.com; dkim=pass header.d=example.com'), 'john@example.com', ['mx.msp.test']) === 'unauthenticated', 'verdict: attacker-written Authentication-Results pass (other authserv-id) is ignored');
$ok($eval($ar('anything', 'dmarc=pass header.from=example.com'), 'john@example.com', []) === 'unauthenticated', 'verdict: with no trusted authserv-id configured an Authentication-Results pass is never believed');
$ok($eval($ar('mx.msp.test', 'dmarc=fail header.from=example.com'), 'john@example.com', ['mx.msp.test']) === 'fail', 'verdict: trusted Authentication-Results fail -> fail');
$ok($eval($ar('anything', 'dmarc=fail header.from=example.com'), 'john@other.test', []) === 'unverified', 'verdict (RR3-1): an Authentication-Results fail on a no-DMARC domain is processed and flagged, not held');
$ok($eval($ar('MX.MSP.TEST', 'dmarc=pass header.from=example.com'), 'john@example.com', ['mx.msp.test']) === 'pass', 'authserv-id comparison is case-insensitive');
// SPF through the Received header, only when the MX is trusted
$dm->txt['example.com'] = ['v=spf1 ip4:203.0.113.0/24 -all'];
$spfMsg = "Return-Path: <bounce@example.com>\r\nReceived: from mail.example.com (mail.example.com [203.0.113.9]) by mx.msp.test with ESMTPS; Mon, 16 Nov 2026 10:00:00 +0000\r\n" . $forged;
$ok($eval($spfMsg, 'john@example.com', [], false) === 'unauthenticated', 'verdict: SPF is not consulted unless the MX is declared trusted');
$ok($eval($spfMsg, 'john@example.com', [], true) === 'pass', 'verdict: trusted MX + SPF pass aligned with From -> pass');
$spoofIp = str_replace('203.0.113.9', '198.51.100.99', $spfMsg);
$ok($eval($spoofIp, 'john@example.com', [], true) === 'fail', 'verdict: trusted MX + SPF fail from a foreign IP on a p=reject domain -> fail');
$ok($eval(str_replace('bounce@example.com', 'bounce@evil.test', $spfMsg), 'john@example.com', [], true) !== 'pass', 'verdict: SPF pass for an unaligned envelope domain is not a pass');
$ok($eval(str_replace('203.0.113.9', '10.0.0.5', $spfMsg), 'john@example.com', [], true) === 'unauthenticated', 'verdict: a private IP in Received (internal hop) is not used for SPF');
$ok($eval($spfMsg . '', 'john@example.com', [], true, ($t = new FakeDns())) !== 'pass', 'verdict: sanity: no DNS records -> not a pass');
// DNS trouble never turns into a hold or a pass
$dt = new FakeDns(); $dt->fail = ['_dmarc.example.com'];
$ok($eval($forged, 'john@example.com', [], false, $dt) === 'dns_error', 'verdict (RR2-2/RR3-3): a DMARC lookup ERROR is never "no policy": the mail is held under its own reason dns_error');
$dt2 = new FakeDns(); $dt2->fail = ['_dmarc.example.com']; $dt2->txt['sel._domainkey.example.com'] = ["v=DKIM1; k=rsa; p=$pubB64"];
$ok($eval($good, 'john@example.com', [], false, $dt2) === 'pass', 'verdict (RR2-2): a DMARC lookup error does not stop a genuine aligned DKIM pass');

// RR2-2: an attacker SPF record with mx: terms cannot starve the DMARC lookup. The fake resolver has the real resolver's 40-query budget.
final class BudgetDns extends FakeDns {
    public int $budget = 40;
    public function txt(string $n): ?array { return $this->spend() ? parent::txt($n) : null; }
    public function addresses(string $n): ?array { return $this->spend() ? parent::addresses($n) : null; }
    public function mx(string $n): ?array { return $this->spend() ? parent::mx($n) : null; }
    private function spend(): bool { return --$this->budget >= 0; }
}
$bd = new BudgetDns();
$bd->txt['_dmarc.client.test'] = ['v=DMARC1; p=reject'];
$bd->txt['evil.test'] = ['v=spf1 mx:a.evil.test mx:b.evil.test mx:c.evil.test mx:d.evil.test -all'];
foreach (['a', 'b', 'c', 'd'] as $x) { $hosts = []; for ($i = 1; $i <= 10; $i++) { $hosts[] = "m$i.$x.evil.test"; $bd->a["m$i.$x.evil.test"] = ['192.0.2.' . $i]; } $bd->mx["$x.evil.test"] = $hosts; }
$spoof = "Return-Path: <bounce@evil.test>\r\nReceived: from mail.evil.test (mail.evil.test [203.0.113.77]) by mx.msp.test with ESMTPS; Mon, 16 Nov 2026 10:00:00 +0000\r\nFrom: CEO <ceo@client.test>\r\nTo: help@msp.test\r\nSubject: [TCK-123] re\r\n\r\nhi\r\n";
$ok($eval($spoof, 'ceo@client.test', [], true, $bd) !== 'none', 'RR2-2: mx-heavy attacker SPF + mx_trusted: the spoof of a p=reject domain is NOT processed (was: none)');
$bd2 = new BudgetDns(); $bd2->txt = $bd->txt; $bd2->a = $bd->a; $bd2->mx = $bd->mx;
$ok($eval($spoof, 'ceo@client.test', [], true, $bd2) === 'unauthenticated', 'RR2-2: ... it is held as unauthenticated');
$bd3 = new BudgetDns(); $bd3->txt = $bd->txt; $bd3->a = $bd->a; $bd3->mx = $bd->mx;
$spfOnly = new SpfChecker($bd3);
$ok($spfOnly->check('203.0.113.77', 'evil.test') === 'permerror' && $bd3->queries <= SpfChecker::MAX_QUERIES, 'RR2-2: SPF counts the A/AAAA lookups of MX hosts: permerror within ' . SpfChecker::MAX_QUERIES . ' queries (used ' . $bd3->queries . ')');
$vd = new FakeDns(); $vd->txt['void.test'] = ['v=spf1 a:n1.void.test a:n2.void.test a:n3.void.test -all'];
$ok((new SpfChecker($vd))->check('203.0.113.1', 'void.test') === 'permerror', 'RR2-2: more than 2 void lookups -> permerror (RFC 7208 4.6.4)');
$vd2 = new FakeDns(); $vd2->txt['void2.test'] = ['v=spf1 a:n1.void.test a:n2.void.test -all'];
$ok((new SpfChecker($vd2))->check('203.0.113.1', 'void2.test') === 'fail', 'RR2-2: two void lookups are still allowed');

// RR2-5: evidence of failure holds the mail whatever the DMARC policy is
$ok($eval(str_replace('Please help.', 'Send money.', $good), 'john@example.com', [], false, $relaxedDns = (function () use ($pubB64) { $d = new FakeDns(); $d->txt['sel._domainkey.example.com'] = ["v=DKIM1; k=rsa; p=$pubB64"]; $d->txt['_dmarc.example.com'] = ['v=DMARC1; p=none']; return $d; })()) === 'unverified', 'RR3-1: tampered DKIM from a p=none domain -> unverified (processed and flagged)');
$nod = new FakeDns(); $nod->txt['sel._domainkey.example.com'] = ["v=DKIM1; k=rsa; p=$pubB64"];
$ok($eval(str_replace('Please help.', 'Send money.', $good), 'john@example.com', [], false, $nod) === 'unverified', 'RR3-1: tampered DKIM from a domain with NO DMARC record -> unverified (processed and flagged)');
$nod->txt['example.com'] = ['v=spf1 ip4:203.0.113.0/24 -all'];
$spfFailMsg = "Return-Path: <bounce@example.com>\r\nReceived: from x (x [198.51.100.99]) by mx.msp.test with ESMTPS; Mon, 16 Nov 2026 10:00:00 +0000\r\nFrom: John <john@example.com>\r\n\r\nhi\r\n";
$ok($eval($spfFailMsg, 'john@example.com', [], true, $nod) === 'unverified', 'RR3-1/2: trusted-MX ALIGNED SPF hard fail, no DMARC record -> unverified (processed and flagged)');
$ok($eval($spfFailMsg, 'john@example.com', [], false, $nod) === 'none', 'RR2-5: unauthenticated but no evidence of failure and no enforcing DMARC -> unchanged (none)');
$ok($eval('', 'john@example.com') === 'unauthenticated', 'verdict: missing raw message cannot be verified -> held on a p=reject domain, not waved through');
$ok(SenderAuth::parseIdList("Mx.One.test, mx2.test;evil'x") === ['mx.one.test', 'mx2.test'] || SenderAuth::parseIdList("Mx.One.test, mx2.test") === ['mx.one.test', 'mx2.test'], 'authserv-id list parsing');
// wiring
$p = (string) file_get_contents("$root/cron/ticket_email_parser.php");
$ok(str_contains($p, 'SenderAuth(') && str_contains($p, "'unauthenticated'") && str_contains($p, "'auth_failed'") && strpos($p, 'SenderAuth(') < strpos($p, "switch (\$route['action'])"), 'parser runs SenderAuth before threading/filing and holds to Mail requests');

// ---- RR3-1: a signature broken in transit is flagged on unenforced domains, held on enforcing ones / on opt-in ----------------------------
$footer = "\r\n--\r\nSent through the Example Corp mailing list\r\n";
$listed = $good . $footer;   // a genuinely signed message that a list server appended a footer to
$ok($v->verify($listed)[0]['result'] === 'fail', 'RR3-1 fixture: the real signature really breaks with the appended footer (body hash)');
$pn = new FakeDns(); $pn->txt['sel._domainkey.example.com'] = ["v=DKIM1; k=rsa; p=$pubB64"]; $pn->txt['_dmarc.example.com'] = ['v=DMARC1; p=none'];
$ok($eval($listed, 'john@example.com', [], false, $pn) === 'unverified', 'RR3-1 (a): valid signature + list footer on a p=none domain -> processed and flagged (unverified), not held');
$nd = new FakeDns(); $nd->txt['sel._domainkey.example.com'] = ["v=DKIM1; k=rsa; p=$pubB64"];
$ok($eval($listed, 'john@example.com', [], false, $nd) === 'unverified', 'RR3-1 (a): same on a domain with no DMARC record -> unverified');
$ok((new SenderAuth($pn))->evaluate($listed, 'john@example.com', [], false, true) === 'fail', 'RR3-1: opt-in "hold unenforced failures" holds the footer-broken mail');
$pr = new FakeDns(); $pr->txt['sel._domainkey.example.com'] = ["v=DKIM1; k=rsa; p=$pubB64"]; $pr->txt['_dmarc.example.com'] = ['v=DMARC1; p=quarantine'];
$ok($eval($listed, 'john@example.com', [], false, $pr) === 'fail', 'RR3-1: the same broken mail on an enforcing (quarantine) domain is held (fail)');
$ok($eval($good, 'john@example.com', [], false, $pn) === 'pass', 'RR3-1: the untouched signed mail is still a pass');
$ok(str_contains(SenderAuth::unverifiedNote(), 'Sender not verified: DKIM signature did not validate'), 'RR3-1: the flag note wording');
// a real spoof: forged From, no valid signature, aligned SPF fail from a foreign IP (trusted MX)
$spoofMsg = "Return-Path: <ceo@example.com>\r\nReceived: from evil (evil [198.51.100.99]) by mx.msp.test with ESMTPS; Mon, 16 Nov 2026 10:00:00 +0000\r\nFrom: CEO <ceo@example.com>\r\nTo: help@msp.test\r\nSubject: wire money\r\n\r\nhi\r\n";
$sp = function (string $dmarc) { $d = new FakeDns(); $d->txt['example.com'] = ['v=spf1 ip4:203.0.113.0/24 -all']; if ($dmarc !== '') { $d->txt['_dmarc.example.com'] = [$dmarc]; } return $d; };
$ok($eval($spoofMsg, 'ceo@example.com', [], true, $sp('v=DMARC1; p=reject')) === 'fail', 'RR3-1 (b): spoof (no signature, aligned SPF fail) on an enforcing domain -> held (fail)');
$ok((new SenderAuth($sp('v=DMARC1; p=none')))->evaluate($spoofMsg, 'ceo@example.com', [], true, true) === 'fail', 'RR3-1 (c): same spoof on p=none with the opt-in ON -> held (fail)');
$ok((new SenderAuth($sp('v=DMARC1; p=none')))->evaluate($spoofMsg, 'ceo@example.com', [], true, false) === 'unverified', 'RR3-1 (c): same spoof on p=none with the opt-in OFF -> processed + flagged (unverified)');
$ok((new SenderAuth($sp('')))->evaluate($spoofMsg, 'ceo@example.com', [], true, true) === 'fail', 'RR3-1 (c): ... and on a domain with no DMARC record, opt-in ON -> held');

// ---- RR3-2: only an ALIGNED SPF failure is evidence --------------------------------------------------------------------------------
$espMsg = str_replace('Return-Path: <ceo@example.com>', 'Return-Path: <bounce@esp.test>', $spoofMsg);
$esp = $sp(''); $esp->txt['esp.test'] = ['v=spf1 ip4:192.0.2.0/24 -all'];
$ok((new SenderAuth($esp))->evaluate($espMsg, 'ceo@example.com', [], true, true) === 'none', 'RR3-2: SPF fail on an UNALIGNED envelope domain (ESP) is not evidence, even with hold-unenforced on -> none');
$esp2 = $sp('v=DMARC1; p=reject'); $esp2->txt['esp.test'] = ['v=spf1 ip4:192.0.2.0/24 -all'];
$ok($eval($espMsg, 'ceo@example.com', [], true, $esp2) === 'unauthenticated', 'RR3-2: on an enforcing domain it is still not "fail" evidence: unauthenticated (nothing vouched)');
$ok((new SenderAuth($sp('')))->evaluate($spoofMsg, 'ceo@example.com', [], true, false) === 'unverified', 'RR3-2: the aligned SPF fail still counts');

// ---- RR3-3: DNS error is its own verdict --------------------------------------------------------------------------------------------
$de = new FakeDns(); $de->fail = ['_dmarc.example.com'];
$sa = new SenderAuth($de);
$ok($sa->evaluate($forged, 'john@example.com') === 'dns_error' && str_contains($sa->lastDetail()['detail'], 'DNS error'), 'RR3-3: a failed _dmarc lookup is labelled dns_error (not "possibly spoofed")');
$de->fail = [];
$ok($sa->evaluate($forged, 'john@example.com') === 'none', 'RR3-3: once DNS recovers the same mail evaluates normally (none: no policy published)');

// ---- RR3-4: the SPF query limit ---------------------------------------------------------------------------------------------------------
$q = new FakeDns();
$inc = ''; for ($i = 1; $i <= 7; $i++) { $inc .= " include:i$i.test"; $q->txt["i$i.test"] = ['v=spf1 ip4:10.1.' . $i . '.0/24 -all']; }
$q->txt['valid.test'] = ['v=spf1 a mx' . $inc . ' ip4:203.0.113.5 -all'];
$q->a['valid.test'] = ['198.51.100.1']; $mxh = []; for ($i = 1; $i <= 5; $i++) { $mxh[] = "mx$i.valid.test"; $q->a["mx$i.valid.test"] = ['198.51.100.' . (10 + $i)]; } $q->mx['valid.test'] = $mxh;
$ok((new SpfChecker($q))->check('203.0.113.5', 'valid.test') === 'pass', 'RR3-4: RFC-valid record (9 mechanisms, 5 MX hosts) passes (was permerror at 21 queries); queries used ' . $q->queries);
$q2 = clone $q; $q2->queries = 0;
$ok((new SpfChecker($q2))->check('8.8.8.8', 'valid.test') === 'fail', 'RR3-4: ... and fails normally for a foreign IP (all terms evaluated)');
$q3 = new FakeDns(); $terms = ''; for ($i = 1; $i <= 9; $i++) { $terms .= " mx:m$i.evil.test"; $hs = []; for ($j = 1; $j <= 10; $j++) { $hs[] = "h$j.m$i.evil.test"; $q3->a["h$j.m$i.evil.test"] = ['192.0.2.' . $j]; } $q3->mx["m$i.evil.test"] = $hs; }
$q3->txt['evil2.test'] = ['v=spf1' . $terms . ' -all'];
$ok((new SpfChecker($q3))->check('203.0.113.77', 'evil2.test') === 'permerror' && $q3->queries <= SpfChecker::MAX_QUERIES + 1, 'RR3-4: attacker record with 9 mx: terms of 10 hosts still ends permerror within the query cap (used ' . $q3->queries . ')');
$q4 = new FakeDns(); $q4->txt['evil3.test'] = ['v=spf1 mx:a.test mx:b.test mx:c.test mx:d.test mx:e.test mx:f.test mx:g.test mx:h.test mx:i.test mx:j.test mx:k.test -all'];
$ok((new SpfChecker($q4))->check('203.0.113.77', 'evil3.test') === 'permerror', 'RR3-4: the 10 DNS-mechanism limit is kept (11 terms -> permerror)');
$bdm = new BudgetDns(); $bdm->txt = $q3->txt; $bdm->a = $q3->a; $bdm->mx = $q3->mx; $bdm->txt['_dmarc.client.test'] = ['v=DMARC1; p=reject'];
$spoof3 = str_replace(['evil.test', 'ceo@client.test'], ['evil2.test', 'ceo@client.test'], $spoof);
$ok($eval($spoof3, 'ceo@client.test', [], true, $bdm) === 'unauthenticated', 'RR3-4: the attacker scenario still ends unauthenticated (held) on a p=reject domain');
exit($f ? 1 : 0);
