<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT2 MEDIUM 3: the setup-wizard restore accepts every .htaccess the current backup code writes, still refuses real handlers and traversal. No DB. */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$src = getenv('RT2_SETUP_FUNCTIONS') ?: "$root/setup/setup_functions.php";
require_once $src;
$tmp = sys_get_temp_dir() . '/rt2_setuphta_' . bin2hex(random_bytes(4)); mkdir($tmp);
$mk = function (array $files) use ($tmp): ZipArchive { $p = $tmp . '/' . bin2hex(random_bytes(3)) . '.zip'; $z = new ZipArchive; $z->open($p, ZipArchive::CREATE); foreach ($files as $n => $c) { $z->addFromString($n, $c); } $z->close(); $z = new ZipArchive; $z->open($p); return $z; };
$opts = ['blocked_exts' => ['php','php3','php4','php5','php7','php8','phps','phtml','phar','cgi','pl','jsp','asp','aspx','htaccess','user.ini'], 'content_scan' => false];
// Real content the current code writes: repo uploads/.htaccess, and the strings in functions.php / settings_notification.php / rmm_linux_store.php
$real = [
  'uploads/.htaccess' => (string) file_get_contents("$root/uploads/.htaccess"),
  'uploads/kb/.htaccess' => "# IT-DS-34: never served directly; files are delivered by a PHP script after an access check.\nRequire all denied\n",
  'uploads/x/.htaccess' => "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n",
  'uploads/y/.htaccess' => "Require all denied\nOptions -Indexes -ExecCGI\n",
];
foreach ($real as $n => $c) {
    $r = extractUploadsZipWithValidationReport($mk([$n => $c, 'uploads/index.php' => '']), "$tmp/r" . md5($n), $opts);
    $ok($r['ok'] === true && is_file("$tmp/r" . md5($n) . "/$n"), "real backup .htaccess accepted: $n");
}
foreach ([
  'AddHandler' => "# comment\nAddHandler application/x-httpd-php .jpg\n",
  'SetHandler' => "Require all denied\nSetHandler application/x-httpd-php\n",
  'Options on' => "Options +ExecCGI\n",
  'Options mixed' => "Options -Indexes +ExecCGI\n",
  'auto_prepend' => "php_value auto_prepend_file /tmp/x\n",
  'rewrite' => "RewriteEngine On\n",
  'inline comment trick' => "Require all denied # x\nAddType x y\n",
  'IfModule payload' => "<IfModule mod_php.c>\nphp_value auto_prepend_file x\n</IfModule>\n",
] as $label => $c) {
    $r = extractUploadsZipWithValidationReport($mk(['uploads/.htaccess' => $c]), "$tmp/h" . md5($label), $opts);
    $ok($r['ok'] === false, "hostile .htaccess still refused: $label");
}
foreach (['../evil/.htaccess', '../../x.txt', 'uploads/../../x.txt', '/abs/x.txt'] as $n) {
    $r = extractUploadsZipWithValidationReport($mk([$n => "Require all denied\n"]), "$tmp/t" . md5($n), $opts);
    $ok($r['ok'] === false && !file_exists("$tmp/x.txt"), "traversal still refused: $n");
}
exec('rm -rf ' . escapeshellarg($tmp));
exit($fails === 0 ? 0 : 1);
