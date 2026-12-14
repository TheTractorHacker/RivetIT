<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT3-ZERO-ROW: a user whose only department grant is client 0 is restricted (to department-less records), not unrestricted. No DB needed. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
dsF_load_function($root . '/functions.php', 'clientAccessScopeSql');
// the exact lines load_user_session.php runs after reading the permission rows
$src = (string) file_get_contents($root . '/includes/load_user_session.php');
preg_match('/\$client_access_array = array_values\(array_filter.*?\n\$client_access_string = implode\([^\n]*\n/s', $src, $m);
dsF_ok(!empty($m[0]), 'load_user_session normalisation block found');
$load = function (array $rows) use ($m): string { $client_access_array = $rows; eval($m[0]); return $client_access_string; };
$scope = function (string $s): string { $GLOBALS['client_access_string'] = $s; $GLOBALS['session_is_admin'] = false; return clientAccessScopeSql('ticket_client_id'); };
dsF_ok($load([]) === '', 'no grant rows: unrestricted (empty string)');
dsF_ok($load(['1', '2']) === '1,2', 'real grants kept');
$z = $load(['0']);
dsF_ok($z !== '' && (bool) $z === true, "only a client-0 row: the string is truthy (was '0', which PHP treats as false) - got '$z'");
dsF_ok($load(['0', '3']) === '3', 'a stray 0 beside real grants is dropped');
dsF_ok($scope($z) === ' AND ticket_client_id = 0', 'only-client-0 user is scoped to department-less records');
dsF_ok($scope('0') === ' AND ticket_client_id = 0', "the old string '0' also scopes instead of returning no restriction");
dsF_ok($scope('') === '', 'no rows still unrestricted');
dsF_ok($scope('1,2') === ' AND (ticket_client_id = 0 OR ticket_client_id IN (1,2))', 'normal restricted scope unchanged');
dsF_done();
