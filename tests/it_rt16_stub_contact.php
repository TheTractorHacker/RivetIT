<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (tests/redis_isolation_scan.php requires it as the first statement)
// RT-GATE-HELPER (not a test: loaded by rtB_run, see tests/support/launch_gate.sh)
// gate:helper (IT-RT17: not a test; tests/support/launch_gate.sh skips files carrying this marker)
// IT-RT16 test stub: the rt13 contact stub (tests/support/rt13_stub_contact.php) with SEPARATE module levels: module_client from RT16_CLIENT, module_support from RT16_SUPPORT
// (the stock stub answers one RT12_LEVEL for every module). The two stock files are loaded with their lookupUserPermission() line removed.
function lookupUserPermission($module) { return (int) getenv($module === 'module_client' ? 'RT16_CLIENT' : 'RT16_SUPPORT'); }
$base = dirname(__DIR__) . '/tests/support/';
$mv = preg_replace('/^function lookupUserPermission\(.*$/m', '', (string) file_get_contents($base . 'rt12_stub_move.php'));
eval('?>' . str_replace('__DIR__', var_export($base, true), $mv));
$c13 = preg_replace('/^require_once __DIR__ \. \'\/rt12_stub_move\.php\';$/m', '', (string) file_get_contents($base . 'rt13_stub_contact.php'));
eval('?>' . $c13);
