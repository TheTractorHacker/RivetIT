<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // the common test bootstrap (never reach the live Redis)
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/*
 * Security pages: detections list, deployment buttons, department and role checks, the New deployment selector.
 * Pure checks need no database; the rest need a schema-only scratch DB with the Security tables:
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=scratch_... RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/it_sec_pages_hardening_test.php
 */
$root = dirname(__DIR__);
require_once $root . '/includes/security_guards.php';
$pass = 0; $fail = 0;
$ok = function (bool $c, string $l) use (&$pass, &$fail) { if ($c) { $pass++; echo "  ok   $l\n"; } else { $fail++; echo "  FAIL $l\n"; } };

echo "== department check\n";
$visible = [21 => 'Warehouse', 22 => 'Engineering'];
$ok(rivetSecClientVisible($visible, 0) && rivetSecClientVisible($visible, 22), 'no department and a visible department pass');
$ok(!rivetSecClientVisible($visible, 23) && !rivetSecClientVisible($visible, -1), 'a hidden or unknown department is refused');
$ok(str_contains(file_get_contents("$root/agent/post/security.php"), 'rivetSecClientVisible('), 'the Security form handler uses the check');

$ok(rivetSecWording('Wazuh is not configured for this client.') === 'Wazuh is not configured for this department.' && rivetSecWording('Clients') === 'Departments', 'messages say department, not client');

echo "== deployment buttons\n";
$dev = static fn (int $id, string $state, string $wave = 'main', ?int $prev = null): array => ['device_id' => $id, 'state' => $state, 'wave' => $wave, 'previous_revision_id' => $prev];
$ok(rivetSecDeploymentActions('awaiting_approval', [$dev(1, 'awaiting_approval')])['deployment'] === ['start', 'cancel'], 'awaiting approval offers Start');
$a = rivetSecDeploymentActions('queued', [$dev(1, 'offline'), $dev(2, 'failed'), $dev(3, 'successful', 'main', 5), $dev(4, 'applying')]);
$ok($a['devices'][1] === ['retry'] && $a['devices'][2] === ['retry'] && $a['devices'][3] === ['rollback'] && $a['devices'][4] === [], 'offline and failed computers offer Retry');
$ok(rivetSecDeploymentActions('canceled', [$dev(1, 'offline')])['devices'][1] === [], 'a canceled deployment offers no Retry');

echo "== Start message\n";
$ok(str_starts_with(rivetSecStartMessage('awaiting_approval'), 'Nothing was sent') && rivetSecStartMessage('queued') === 'Deployment started.', 'Start says what happened');

echo "== New deployment selector\n";
$js = file_get_contents("$root/includes/security_list.php");
$ok(str_contains($js, 'document.addEventListener("change"') && str_contains($js, '[data-sec-autosubmit]'), 'the autosubmit listener is delegated, so a select printed after the script works');

echo "== configuration form gate\n";
$h = file_get_contents("$root/agent/post/config_mgmt.php");
$ok(str_contains($h, 'rivetSecConfigAllowed(') && strpos($h, 'rivetSecConfigAllowed(') < strpos($h, "rivetRmmAutoStr('action'"), 'the gate runs before any action is read');

if (getenv('RIVETIT_TEST_DB') !== '1') {
    echo "  skip database checks (set RIVETIT_TEST_DB=1 and a scratch database)\n";
} else {
    $name = (string) getenv('RIVETIT_TEST_DB_NAME');
    if (!str_contains($name, 'scratch') && !str_starts_with($name, 'scr_')) { fwrite(STDERR, "Refusing: the test database name must be a scratch one.\n"); exit(2); }
    $db = mysqli_connect('localhost', (string) getenv('RIVETIT_TEST_DB_USER'), (string) getenv('RIVETIT_TEST_DB_PASS'), $name);
    echo "== detections are read in full\n";
    $c = 990001;
    mysqli_query($db, "DELETE FROM security_finding WHERE client_id = $c");
    $add = static function (string $ext, string $kind, string $status, string $seen) use ($db, $c): void {
        mysqli_query($db, "INSERT INTO security_finding (client_id, provider, external_id, severity, kind, title, ref_url, first_seen, last_seen, status) VALUES ($c, 'clamav', '$ext', 'high', '$kind', '$ext', '', '$seen', '$seen', '$status')");
    };
    $add('old-threat', 'threat', 'open', '2020-01-01 00:00:00');
    for ($i = 0; $i < 30; $i++) { $add("summary-$i", 'vulnerability', 'open', '2030-01-01 00:00:00'); }
    $add('done-threat', 'threat', 'resolved', '2030-01-01 00:00:00');
    $r = rivetSecDetections($db, [$c], ['threat', 'malware'], ['open', 'acknowledged'], 5000, 10);
    $ok(array_column($r['items'], 'title') === ['old-threat'] && $r['capped'] === false, 'an old open detection is listed although newer findings of other kinds exist');
    $ok($r['items'][0]['last_seen'] === '2020-01-01T00:00:00Z', 'times are marked UTC');
    for ($i = 0; $i < 25; $i++) { $add("t-$i", 'threat', 'open', '2025-01-01 00:00:00'); }
    $ok(count(rivetSecDetections($db, [$c], ['threat'], ['open'], 5000, 10)['items']) === 26, 'all pages are read');
    $cut = rivetSecDetections($db, [$c], ['threat'], ['open'], 20, 10);
    $ok(count($cut['items']) === 20 && $cut['capped'] === true, 'a cut list says it is cut');
    $ok(rivetSecDetections($db, [], ['threat'], ['open'])['items'] === [], 'no department, nothing');
    mysqli_query($db, "DELETE FROM security_finding WHERE client_id = $c");

    echo "== configuration form roles\n";
    require_once $root . '/vendor/autoload.php';
    require_once $root . '/includes/security_roles_guard.php';
    $admin = mysqli_fetch_row(mysqli_query($db, 'SELECT u.user_id FROM users u JOIN user_roles r ON r.role_id = u.user_role_id WHERE r.role_is_admin = 1 AND u.user_status = 1 AND u.user_type = 1 AND u.user_archived_at IS NULL LIMIT 1'));
    $tech = mysqli_fetch_row(mysqli_query($db, 'SELECT u.user_id FROM users u JOIN user_roles r ON r.role_id = u.user_role_id WHERE r.role_is_admin = 0 AND u.user_status = 1 AND u.user_type = 1 AND u.user_archived_at IS NULL LIMIT 1'));
    if ($admin && $tech) {
        mysqli_query($db, 'UPDATE settings SET config_rmm_approve_scripts_lvl3 = 0 WHERE company_id = 1');
        $ok(rivetSecConfigAllowed($db, (int) $admin[0]), 'an administrator may post');
        $ok(!rivetSecConfigAllowed($db, (int) $tech[0]), 'a technician may not');
    } else {
        echo "  skip role checks (the scratch database has no administrator and technician)\n";
    }
}
echo "\n$pass passed, $fail failed\n";
exit($fail === 0 ? 0 : 1);
