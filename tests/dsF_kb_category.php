<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IT-DS-96: KB category parent must be in the same department (scratch DB) and the handlers check the stored department. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
require $root . '/includes/access_guard.php';
$db = dsF_db();
$db->query("DELETE FROM kb_categories");
foreach ([[1, 0], [2, 1], [3, 2]] as [$id, $c]) { $db->query("INSERT INTO kb_categories SET kb_category_id = $id, kb_category_name = 'c$id', kb_category_client_id = $c"); }
dsF_ok(kbCategoryParentOk($db, 0, 5), 'top level always ok');
dsF_ok(kbCategoryParentOk($db, 1, 5), 'global parent ok');
dsF_ok(kbCategoryParentOk($db, 2, 1), 'same-department parent ok');
dsF_ok(!kbCategoryParentOk($db, 3, 1), 'a department-2 parent under a department-1 category is refused');
dsF_ok(!kbCategoryParentOk($db, 99, 1), 'unknown parent refused');
$s = (string) file_get_contents($root . '/agent/post/kb_category.php');
dsF_ok(substr_count($s, 'kbCategoryParentOk(') === 2 && str_contains($s, '$delete_category_client') && str_contains($s, '$stored_category'), 'add and edit check the parent; edit and delete check the stored department');
$db->query("DELETE FROM kb_categories");
dsF_done();
