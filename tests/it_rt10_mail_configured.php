<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT10 lane A: ONE mail-on predicate (smtp_host OR smtp_provider) for approval reachability and for the four approval mail branches; an internal approval of a
 * project-only task is refused (its link pointed at a page with no approve action). Source checks always; the settings check needs a scratch DB (DSC_DB, DSC_SOCK). */
$root = dirname(__DIR__);
$fail = 0;
$ok = function (bool $c, string $m) use (&$fail): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fail++; } };
$task = (string) file_get_contents($root . '/agent/post/task.php');
$pt = (string) file_get_contents($root . '/includes/project_tasks.php');
$code = preg_replace('~//[^\n]*~', '', $task);
$ok(!str_contains((string) $code, '!empty($config_smtp_host)'), 'M1: agent/post/task.php no longer tests smtp_host alone');
$ok(substr_count((string) $code, '$mail_on && $scope == \'client\'') >= 1 && substr_count((string) $code, '$mail_on') >= 3, 'M2: the approval mail branches use $mail_on (IT-RT16: one client branch for every type, per-recipient links)');
$ok(str_contains($task, '$mail_on = mailConfigured($mysqli);') && str_contains($pt, 'function mailConfigured') && str_contains($pt, 'mailConfigured($mysqli);'), 'M3: reachability and sending share mailConfigured()');
$ok((bool) preg_match('~\$scope === \'internal\' && \$ticket_id < 1~', $task), 'M4: an internal approval on a project-only task is refused');
$mq = (string) file_get_contents($root . '/cron/mail_queue.php');
$ok((bool) preg_match('~if \(empty\(\$config_smtp_provider\) && empty\(\$config_smtp_host\)\) \{\s*logApp\("Cron-Mail-Queue", "info", "SMTP sending skipped~', $mq), 'M8: IT-RT11 cron/mail_queue.php skips only when BOTH provider and host are empty (a host alone is standard SMTP, as mailConfigured() counts it)');
if (getenv('DSC_DB') && getenv('DSC_SOCK')) {
    $m = itrtDb();
    require_once $root . '/includes/project_tasks.php';
    mysqli_query($m, "INSERT INTO settings (company_id, config_current_database_version) SELECT 1, '2.6.237' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
    mysqli_query($m, "UPDATE settings SET config_smtp_host = '', config_smtp_provider = 'microsoft_oauth' WHERE company_id = 1");
    $ok(mailConfigured($m) === true, 'M5: host empty + provider microsoft_oauth counts as mail on');
    mysqli_query($m, "UPDATE settings SET config_smtp_host = '', config_smtp_provider = '' WHERE company_id = 1");
    $ok(mailConfigured($m) === false, 'M6: neither host nor provider: mail off');
    mysqli_query($m, "UPDATE settings SET config_smtp_host = 'smtp.example.com', config_smtp_provider = '' WHERE company_id = 1");
    $ok(mailConfigured($m) === true, 'M7: host only: mail on');
    mysqli_query($m, "UPDATE settings SET config_smtp_host = '', config_smtp_provider = '' WHERE company_id = 1");
} else {
    // IT-RT15: a section that did not run is a SKIP (run_tests.sh reports PARTIAL and the strict gate fails it), never a NOTE on a green run
    echo "SKIP  no scratch DB (DSC_DB/DSC_SOCK): settings checks M5-M7 not run\n";
}
echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
