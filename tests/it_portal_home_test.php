<?php
require_once __DIR__ . '/support/test_bootstrap.php';

/* Employee portal: Home leads with help, then what waits for me, tickets and devices, and only then the department figures; "Needs
 * attention" stays limited to primary and technical contacts; the top bar has a "More" menu for what does not fit. No database. */

chdir(dirname(__DIR__));
$index = file_get_contents('client/index.php');
$home = file_get_contents('client/includes/employee_home.php');
$header = file_get_contents('client/includes/header.php');
$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};

$marks = ["\$eh_blocks['help'];", '// Waiting for me', "\$eh_blocks['requests'] !== ''", '<!-- Recent Tickets -->', "echo \$eh_blocks['notices'];", '<!-- Stat cards -->', '<!-- Needs Attention -->', '<!-- Quick Links -->'];
$at = array_map(static fn (string $m) => strpos($index, $m), $marks);
$sorted = $at;
sort($sorted);
$check(!in_array(false, $at, true) && $at === $sorted, 'home order: help, waiting, tickets and devices, notices, department figures, quick links');
$check(str_contains($index, "if (\$session_contact_primary == 1 || \$session_contact_is_technical_contact) {\n    \$alert_sources"), 'expiry items are collected only for primary and technical contacts');
$check(str_contains($index, "<?php if (\$portal_is_tech) { ?>\n<!-- Needs Attention -->"), 'and shown only to them');
$check(str_contains($home, "\$eh_blocks['quiet'][] = 'Your training is up to date.';") && str_contains($home, "\$eh_blocks['quiet'][] = 'Nothing is waiting for your approval.';"), 'nothing waiting is one line, not an empty card');
$check(str_contains($index, "'No reply yet'") && str_contains($home, "'No reply yet'") && str_contains(file_get_contents('client/tickets.php'), "'No reply yet'"), 'an unanswered ticket says so');
$check(substr_count($header, '<li class="nav-item" data-nav-keep>') === 5 && str_contains($header, 'data-portal-more-menu'), 'five entries are kept longest and the rest can move under More');
$check(str_contains(file_get_contents('js/portal.js'), 'if (window.innerWidth === width) { return; }'), 'the bar is measured again only when the width changes');

preg_match_all('/index\.php#([A-Za-z0-9_-]+)/', file_get_contents('src/Portal/PortalFeed.php'), $anchors);
$missing = array_filter(array_unique($anchors[1]), static fn (string $id): bool => !preg_match('/id="' . preg_quote($id, '/') . '"/', $index . $home));
$check(count($anchors[1]) >= 2 && $missing === [], 'every index.php#… link in the notifications feed has its id on Home: ' . implode(', ', $missing));

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
