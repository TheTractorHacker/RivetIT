<?php
// IT-DATA-1: checkFileUpload() names are random, not derived from content.
require_once __DIR__ . '/support/test_bootstrap.php';
$src = file_get_contents(__DIR__ . '/../functions.php');
preg_match('/^function checkFileUpload\(.*?^}\n/ms', $src, $m) or die("FAIL cannot extract\n");
preg_match('/^function isUploadReferenceName\(.*?^}\n/ms', $src, $m2) or die("FAIL cannot extract2\n");
eval($m[0] . $m2[0]);
$tmp = tempnam(sys_get_temp_dir(), 'up'); file_put_contents($tmp, 'same bytes');
$f = ['name' => 'a.pdf', 'tmp_name' => $tmp, 'size' => 10];
$a = checkFileUpload($f, ['pdf']); $b = checkFileUpload($f, ['pdf']);
$fail = 0;
if ($a === $b) { echo "FAIL same content gives same name\n"; $fail++; }
if (strpos($a, md5('same bytes')) !== false) { echo "FAIL name contains content md5\n"; $fail++; }
if (!preg_match('/^[0-9a-f]{32}\.pdf$/', $a) || !isUploadReferenceName($a)) { echo "FAIL shape $a\n"; $fail++; }
if (!isUploadReferenceName(md5('x') . 'Ab.pdf')) { echo "FAIL legacy name rejected\n"; $fail++; }
unlink($tmp);
echo $fail ? "FAILED\n" : "ok\n"; exit($fail ? 1 : 0);
