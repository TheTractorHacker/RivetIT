<?php
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT8-deprecation-prefix: the documented replacement for the Lock/RateLimit shims must use the per-install key prefix, never a bare 'rivetit:'. */
$root = dirname(__DIR__);
$bad = 0;
foreach (['docs/DEPRECATIONS.md', 'src/Redis/Lock.php', 'src/Redis/RateLimit.php'] as $f) {
    $s = (string) file_get_contents("$root/$f");
    $ok = !preg_match("/GlobalRedisClientProvider\(\),\s*'rivetit:'\)/", $s) && str_contains($s, 'rivetRedisKeyPrefix()');
    echo ($ok ? 'PASS' : 'FAIL') . "  $f advises rivetRedisKeyPrefix(), not a bare 'rivetit:'\n";
    $bad += $ok ? 0 : 1;
}
echo $bad ? "FAILED\n" : "ALL PASS\n";
exit($bad ? 1 : 0);
