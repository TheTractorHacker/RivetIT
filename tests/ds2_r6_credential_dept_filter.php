<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-2 follow-up: credentials listed on asset/contact detail pages are limited to the page's department. Static check. */
$root = dirname(__DIR__);
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) { $fails++; } };
$a = (string) file_get_contents("$root/agent/asset_details.php");
$ok((bool) preg_match('/WHERE credential_asset_id = \$asset_id\s+AND credential_client_id = \$client_id/', $a), 'asset page credentials query filters by credential_client_id');
$ok(str_contains($a, 'enforceClientAccess($client_id);') && strpos($a, 'enforceClientAccess($client_id);') < strpos($a, 'Related Credentials Query'), 'client access is enforced before the credentials query');
$c = (string) file_get_contents("$root/agent/contact_details.php");
$ok((bool) preg_match('/WHERE credential_contact_id = \$contact_id\s+AND credential_client_id = " \. intval\(\$client_id\)/', $c), 'contact page credentials query filters by credential_client_id');
exit($fails === 0 ? 0 : 1);
