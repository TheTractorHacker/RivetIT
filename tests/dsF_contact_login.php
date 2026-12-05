<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-93: the contact form cannot rewrite an agent-role login. No DB.  php tests/dsF_contact_login.php */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/access_guard.php';
dsF_ok(contactLoginEditable(['user_type' => 2, 'user_role_id' => 0], false), 'plain department login is editable by a department editor');
dsF_ok(!contactLoginEditable(['user_type' => 2, 'user_role_id' => 7], false), 'department login with an agent role: not editable by a non-admin');
dsF_ok(contactLoginEditable(['user_type' => 2, 'user_role_id' => 7], true), '... but an administrator may');
dsF_ok(!contactLoginEditable(['user_type' => 1, 'user_role_id' => 3], true) && !contactLoginEditable(['user_type' => 1, 'user_role_id' => 0], false), 'an agent login (user_type 1) is never editable through this form');
dsF_ok(!contactLoginEditable(null, true) && !contactLoginEditable(false, true), 'missing login row refused');
$c = (string) file_get_contents($root . '/agent/post/contact.php');
dsF_ok(substr_count($c, 'AND user_type = 2') >= 2 && str_contains($c, 'contactLoginEditable('), 'handler guards with the helper and constrains both UPDATEs to user_type = 2');
dsF_done();
