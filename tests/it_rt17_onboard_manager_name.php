<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* IT-RT17 lane A: the portal onboarding ticket's manager line. getFieldById() SQL-escapes by default and the old code escaped the name AGAIN (sanitizeInput), so O'Brien reached the ticket as
 * O\\\&#039;Brien. The handler now asks for the raw value and encodes once with htmlspecialchars. Real getFieldById against the scratch DB + the line the handler builds. */
putenv('RIVETIT_REDIS_PORT=1'); $_ENV['RIVETIT_REDIS_PORT'] = '1';
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$GLOBALS['mysqli'] = $mysqli = $m;
require_once $root . '/vendor/autoload.php';
require_once $root . '/functions.php';
mysqli_query($m, "INSERT INTO contacts SET contact_name = 'Mary O\\'Brien', contact_client_id = 0");
$id = (int) mysqli_fetch_row(mysqli_query($m, 'SELECT LAST_INSERT_ID()'))[0];
$src = (string) file_get_contents($root . '/client/post.php');
preg_match('/\$ob_manager_name = (.*?);\s*\/\/ IT-RT17/s', $src, $mm);
itrtOk(isset($mm[1]) && str_contains($mm[1], "'raw'") && !str_contains($mm[1], 'sanitizeInput'), 'M1: the handler reads the manager name raw and does not sanitizeInput() it again');
$old = sanitizeInput(getFieldById('contacts', $id, 'contact_name'));
$new = (string) getFieldById('contacts', $id, 'contact_name', 'raw');
$line = '<li>Manager: ' . htmlspecialchars($new) . '</li>';
itrtOk($new === "Mary O'Brien" && $line === '<li>Manager: Mary O&#039;Brien</li>', "M2: the ticket line carries the name once-encoded ($line)");
itrtOk(str_contains(htmlspecialchars($old), '\\\\'), 'M3: (the old two-step value did carry backslashes: ' . htmlspecialchars($old) . ')');
mysqli_query($m, "DELETE FROM contacts WHERE contact_id = $id");
itrtDone();
