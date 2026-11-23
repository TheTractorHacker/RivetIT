<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT-IT-AUTH-6: no staff / portal password hash is created with PASSWORD_DEFAULT (bcrypt) any more: the sites that did go through
 * secPasswordHash() (Argon2id). Static scan of the four creation sites plus a check of what secPasswordHash() makes. */
$root = dirname(__DIR__); $fails = 0;
$ok = function (bool $c, string $m) use (&$fails): void { echo ($c ? 'PASS  ' : 'FAIL  ') . $m . "\n"; if (!$c) { $fails++; } };
foreach (['client/post.php', 'admin/post/users.php', 'admin/post/portal_users.php', 'agent/post/contact.php'] as $f) {
    $s = (string) file_get_contents("$root/$f");
    $ok(!str_contains($s, 'PASSWORD_DEFAULT') && str_contains($s, 'secPasswordHash('), "$f: no PASSWORD_DEFAULT, uses secPasswordHash()");
}
require_once $root . '/includes/security_policy.php';
$h = secPasswordHash('x-Test-Passw0rd!');
$ok(defined('PASSWORD_ARGON2ID') ? str_starts_with($h, '$argon2id$') : str_starts_with($h, '$2y$'), 'secPasswordHash makes Argon2id where PHP has it');
$ok(secPasswordRehashIfNeededExists(), 'a successful sign-in rehashes an old bcrypt hash (secPasswordRehashIfNeeded)');
function secPasswordRehashIfNeededExists(): bool { return function_exists('secPasswordRehashIfNeeded') && str_contains((string) file_get_contents(dirname(__DIR__) . '/login.php'), 'secPasswordRehashIfNeeded'); }
exit($fails === 0 ? 0 : 1);
