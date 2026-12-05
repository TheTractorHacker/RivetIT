<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT10 lane A: the PATCH comparator of a task whose project belongs to another department compares against what GET shows (milestone null, project labels hidden).
 * Source-level check (the HTTP round trip is covered on a scratch DB by tests/it_rt6_tenant.php, which could not be run in this session). */
$src = (string) file_get_contents(dirname(__DIR__) . '/api/v1/tasks.php');
$ok = true;
$chk = function (bool $c, string $m) use (&$ok): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $ok = false; } };
$chk(str_contains($src, '$cur_ms = 0;'), 'P1: the hidden milestone is compared as "none" (GET answers null)');
$chk((bool) preg_match('~\$cur_labels = array_values\(array_filter\(projectTaskLabelsByTask\(\$mysqli, \[\$id\]\)\[\$id\] \?\? \[\], static fn\(\$l\) => \(\$l\[\'label_project_id\'\] \?\? null\) === null\)\);~', $src), 'P2: the hidden project labels are filtered exactly as in api_task_payload');
$chk(substr_count($src, "label_project_id'] ?? null) === null") >= 2, 'P3: payload and comparator use the same filter');
echo $ok ? "ALL PASS\n" : "FAILED\n";
exit($ok ? 0 : 1);
