<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-47: Authentication-Results verdicts (pure) + wiring checks for the parser, the DSN rule and the closed-ticket reply order. No DB. */
$root = dirname(__DIR__);
require_once $root . '/src/Mail/RawHeaders.php';
require_once $root . '/src/Mail/MailAuthentication.php';
use ITFlow\Mail\{MailAuthentication as A, RawHeaders};
$f = 0; $ok = function (bool $c, string $m) use (&$f) { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $f++; } };
$v = fn (string $ar, string $from = 'john@example.com') => A::verdict(RawHeaders::parse("Authentication-Results: $ar\r\nFrom: $from\r\n\r\nbody"), $from);
$ok(A::verdict(RawHeaders::parse("From: a@b.c\r\n\r\n"), 'a@b.c') === 'none', 'no header: unchanged behaviour (none)');
$ok($v('mx.local; spf=pass smtp.mailfrom=example.com; dkim=pass header.d=example.com; dmarc=pass header.from=example.com') === 'pass', 'all pass -> pass');
$ok($v('mx.local; dmarc=fail (p=reject) header.from=example.com') === 'fail', 'dmarc fail -> fail');
$ok($v('mx.local; spf=fail smtp.mailfrom=example.com; dkim=none') === 'fail', 'spf fail with nothing aligned -> fail');
$ok($v('mx.local; spf=fail smtp.mailfrom=example.com; dkim=pass header.d=example.com') === 'pass', 'dkim pass aligned beats spf fail (forwarding) -> pass');
$ok($v('mx.local; dkim=pass header.d=evil.net; spf=fail smtp.mailfrom=example.com') === 'fail', 'dkim pass for ANOTHER domain does not authenticate the From -> fail');
$ok($v('mx.local; spf=pass smtp.mailfrom=bounce.evil.net; dkim=none') === 'none', 'spf pass for an unrelated envelope domain is not alignment -> inconclusive, not trusted');
$ok($v('mx.local; spf=softfail smtp.mailfrom=example.com') === 'none', 'softfail is inconclusive');
$ok($v('mx.local; dkim=fail header.d=example.com') === 'fail', 'dkim fail -> fail');
$ok($v('mx.local; spf=temperror; dkim=none; dmarc=none') === 'none', 'temp errors inconclusive');
$ok($v('mx.local; spf=pass smtp.mailfrom=mail.example.com') === 'pass', 'subdomain alignment accepted');
// only the topmost header counts: an attacker-written one lower down cannot flip it
$h = RawHeaders::parse("Authentication-Results: mx.local; dmarc=fail header.from=example.com\r\nAuthentication-Results: evil; dmarc=pass header.from=example.com\r\n\r\n");
$ok(A::verdict($h, 'john@example.com') === 'fail', 'topmost (our hop) wins over a planted lower header');
$p = (string) file_get_contents($root . '/cron/ticket_email_parser.php');
$ok(str_contains($p, 'SenderAuth(') && str_contains($p, "'auth_failed'"), 'parser holds an authentication-failed sender for review');
$ok(strpos($p, 'SenderAuth(') < strpos($p, "case 'thread':"), 'the check runs before threading into an existing ticket');
$ok(str_contains($p, "'outbound mail'") && str_contains($p, 'original_message_id') && !str_contains($p, 'WHERE ticket_number = $ticket_number LIMIT 1")') || substr_count($p, 'ticket_reply_type = \'System\'') === 1, 'DSN note goes only on the ticket our own outgoing Message-ID names');
$ndr = substr($p, strpos($p, 'function handleInboundNdr'));
$ok(!preg_match('/ticket_number\s*=\s*\$ticket_number/', substr($ndr, 0, strpos($ndr, 'Intake limits'))), 'handleInboundNdr no longer looks a ticket up by a number typed in the bounce subject');
$fn = (string) file_get_contents($root . '/functions.php');
$a = strpos($fn, 'IT-DS-47: the sender check comes BEFORE the auto-reply'); $b = strpos($fn, "addToMailQueue(\$data);\n            }\n            \$meta['outcome'] = 'ticket_closed'");
$ok($a !== false && $b !== false && $a < $b, 'closed-ticket auto-reply is sent only after the sender is verified as a known contact');
exit($f ? 1 : 0);
