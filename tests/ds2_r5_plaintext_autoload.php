<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from a child process
/* IT-DS-twin-R5: ITFlow\Security\PlainText resolves through composer's PSR-4 map (ITFlow\ => src/) with NO web bootstrap and no private autoloader,
 * as it must for cron / sync entry points. */
$root = dirname(__DIR__);
$c = json_decode((string) file_get_contents("$root/composer.json"), true);
$ok = ($c['autoload']['psr-4']['ITFlow\\'] ?? '') === 'src/' && is_file("$root/src/Security/PlainText.php");
echo ($ok ? 'PASS' : 'FAIL') . "  composer maps ITFlow\\ to src/ and src/Security/PlainText.php exists\n";
// resolve exactly as PSR-4 does, in a fresh process with only that rule
$code = 'spl_autoload_register(function($c){$f=' . var_export("$root/src/", true) . '.str_replace("\\\\","/",substr($c,7)).".php"; if(strncmp($c,"ITFlow\\\\",7)===0&&is_file($f)){require $f;}}); echo class_exists("ITFlow\\\\Security\\\\PlainText") && \ITFlow\Security\PlainText::clean("<b>x</b>") !== "" ? "yes" : "no";';
$out = trim((string) shell_exec('php -r ' . escapeshellarg($code) . ' 2>&1'));
echo ($out === 'yes' ? 'PASS' : 'FAIL') . "  class loads and works via the PSR-4 rule alone ($out)\n";
exit($ok && $out === 'yes' ? 0 : 1);
