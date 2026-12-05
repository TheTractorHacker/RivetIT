<?php
require_once dirname(__DIR__) . '/support/test_bootstrap.php';
// IT-RT17 test stub for agent/post/contact.php: the IT-RT16 contact stub (module_client from RT16_CLIENT, module_support from RT16_SUPPORT) with portalApiRevokeTokens() RECORDED
// ('revoke:<user id>' in the runner's "extra" list) instead of ignored, so a test can tell that a sign-in change ended the employee API tokens.
function portalApiRevokeTokens($db, $uid = 0) { $GLOBALS['rt']['extra'][] = 'revoke:' . (int) $uid; }
require_once dirname(__DIR__) . '/it_rt16_stub_contact.php';
