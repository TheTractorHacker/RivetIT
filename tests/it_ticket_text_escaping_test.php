<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * Text from alerts, computers, agents and the people at them must be escaped in ticket details and replies. Pure checks: php tests/it_ticket_text_escaping_test.php
 */
$root = dirname(__DIR__);
require_once $root . '/includes/ticket_text.php';
require_once $root . '/plugins/htmlpurifier/HTMLPurifier.standalone.php';
$pass = 0; $fail = 0;
$ok = function (bool $c, string $l) use (&$pass, &$fail) { if ($c) { $pass++; echo "  ok   $l\n"; } else { $fail++; echo "  FAIL $l\n"; } };

$name = 'PC-<em>front</em> <img src=logo.png>';
$file = 'C:\\tmp\\&lt;draft&gt;report.txt';
$html = rivetTicketLinesHtml(['RMM Alert', 'Hostname: ' . $name, "File: $file\nsecond line"]);
$clean = (new HTMLPurifier(HTMLPurifier_Config::create(['Cache.DefinitionImpl' => null])))->purify($html);
$ok(!preg_match('/<(em|img)[\s>]/i', $html) && !preg_match('/<(em|img)[\s>\/]/i', $clean), 'a computer name with markup stays text');
$ok(str_contains($html, '&lt;img') && str_contains($html, '&amp;lt;draft&amp;gt;'), 'the text is kept as typed, entities included');
$ok(str_contains($html, "<br>\n") && str_contains($clean, 'second line'), 'lines stay separate');
$ok(rivetTicketSubjectText('RMM Alert: <img src=x>') === 'RMM Alert: (img src=x)', 'a subject has no angle brackets');

$q = rivetTicketLinesHtml(['Computer: O\'Brien "Lab" R&D <1>']);
$ok(str_contains($q, 'O\'Brien "Lab" R&amp;D &lt;1&gt;'), 'quotes stay readable between tags');
$ok(rivetTicketPlain($q . '<br>next') === "Computer: O'Brien \"Lab\" R&D <1>\nnext", 'plain text readers get the original text back');

require_once $root . '/src/Automation/Template.php';
$h = \ITFlow\Automation\Template::renderTicketHtml('<p title="{v}">Said {v}</p>', ['v' => 'a" data-x="y\' b']);
$ok($h === '<p title="a&quot; data-x=&quot;y&#039; b">Said a" data-x="y\' b</p>', 'quotes are encoded inside tags and kept in body text');
$ok(mb_strlen(\ITFlow\Automation\Template::renderTicketHtml('{v}', ['v' => str_repeat('x', 900)])) === 900, 'event values are not shortened in ticket details');
$ok(str_contains($src = (string) file_get_contents($root . '/includes/ticket_automation_dispatch.php'), "rivetTicketPlain((string) (\$t['ticket_details']"), 'ticket-created rules read plain text');

echo "== the writers use it\n";
$src = static fn (string $p): string => (string) file_get_contents("$root/$p");
$f = $src('includes/rmm_functions.php');
$ok(str_contains($f, 'rivetTicketLinesHtml(') && str_contains($f, 'rivetTicketSubjectText(') && !str_contains($f, 'implode("\n", $details_lines)'), 'alert tickets');
$g = $src('src/Core/Adapter/Endpoint/EndpointPanelGateway.php');
$ok(substr_count($g, 'rivetTicketTextHtml($body)') === 2, 'tickets and replies from the computer panel');

$c = $src('includes/comet.php');
$ok(substr_count($c, 'rivetTicketTextHtml(') === 2 && substr_count($c, 'rivetTicketSubjectText(') === 2 && !str_contains($c, 'sanitizeInput("Backup '), 'backup alert tickets');
$a = $src('agent/rmm_asset.php');
$ok(!str_contains($a, "addslashes(\$link") && !str_contains($a, '${d.error') , 'asset page: script values and error text');

$p = $src('includes/security_pages.php');
$ok(str_contains($p, "'details' => rivetTicketTextHtml(") && str_contains($p, "'subject' => rivetTicketSubjectText("), 'the Security "Create ticket" button');

echo "== event rule tickets\n";
spl_autoload_register(function ($c) use ($root) { if (str_starts_with($c, 'ITFlow\\')) { $f = $root . '/src/' . str_replace('\\', '/', substr($c, 7)) . '.php'; if (is_file($f)) require $f; } });
if (is_file("$root/vendor/autoload.php")) {
    require_once "$root/vendor/autoload.php";
    $m = new ReflectionMethod(\ITFlow\Automation\Actions\CreateTicketAction::class, 'filled');
    $out = $m->invoke(new \ITFlow\Automation\Actions\CreateTicketAction(), ['subject' => 'Alert on {hostname}', 'details' => 'Computer {hostname} reports {message}', 'priority' => 'Low'], ['hostname' => $name, 'message' => '<b>hi</b>']);
    $ok(!preg_match('/<(em|img)[\s>]/i', $out['details']) && !str_contains($out['subject'], '<'), 'event values are escaped in the details and subject');
} else {
    echo "  skip (no vendor)\n";
}
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
