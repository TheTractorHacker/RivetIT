<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-TENANT-6: KB categories (API and pop-ups), project pop-ups and the department filters stop naming other departments' records.
 * The API block is the real code from api/v1/kb.php run against the scratch DB; pop-ups are checked as source plus the real scope helper. */
require __DIR__ . '/rtB_lib.php';
$root = dirname(__DIR__);
$db = dsF_db(); $mysqli = $db;
rtB_load_functions($root . '/api/v1/includes/api_permissions.php', ['api_client_scope_sql', 'api_key_allowed_client_ids', 'api_key_client_in_sql']);
rtB_load_functions($root . '/functions.php', ['clientAccessScopeSql']);
foreach (['kb_categories', 'user_client_permissions'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("INSERT INTO kb_categories SET kb_category_id = 1, kb_category_name = 'Global', kb_category_client_id = 0");
$db->query("INSERT INTO kb_categories SET kb_category_id = 2, kb_category_name = 'Alpha cat', kb_category_client_id = 1, kb_category_parent_id = 1");
$db->query("INSERT INTO kb_categories SET kb_category_id = 3, kb_category_name = 'Bravo secret cat', kb_category_client_id = 2, kb_category_parent_id = 1");
$db->query("INSERT INTO kb_categories SET kb_category_id = 4, kb_category_name = 'Alpha child of Bravo', kb_category_client_id = 1, kb_category_parent_id = 3");
$db->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");
$src = (string) file_get_contents($root . '/api/v1/kb.php');
$a = strpos($src, "if (\$sub === 'categories') {"); $b = strpos($src, 'api_response(200, $categories);', $a);
$block = substr($src, $a + strlen("if (\$sub === 'categories') {"), $b - $a - strlen("if (\$sub === 'categories') {"));
$api = function (int $uid) use ($block, $mysqli): array {
    $GLOBALS['api_user_id'] = $uid; $GLOBALS['api_key_client_id'] = null; $GLOBALS['api_key_client_ids'] = null;
    $categories = []; $id = null;
    eval($block);
    return $categories;
};
$cats = $api(5);
$names = array_column($cats, 'name');
dsF_ok(!in_array('Bravo secret cat', $names, true) && in_array('Alpha cat', $names, true) && in_array('Global', $names, true), 'T6: API categories hide another department\'s categories for a restricted user');
$child = array_values(array_filter($cats, fn($c) => $c['name'] === 'Alpha child of Bravo'))[0] ?? null;
dsF_ok($child !== null && $child['parent_id'] === 0, 'T6: a hidden parent is not revealed through parent_id');
dsF_ok(count($api(9)) === 4, 'T6: an unrestricted user still gets every category');
// pop-ups
$rd = fn(string $f) => (string) file_get_contents("$root/$f");
foreach (['kb_category_manage', 'kb_category_add', 'kb_category_edit'] as $m) { dsF_ok(str_contains($rd("agent/modals/kb_category/$m.php"), "clientAccessScopeSql('kb_category_client_id')"), "T6: $m.php scopes its category list"); }
dsF_ok(str_contains($rd('agent/modals/kb_category/kb_category_edit.php'), 'enforceClientAccess(intval($row[\'kb_category_client_id\']))'), 'T6: kb_category_edit.php checks the category\'s department');
foreach (['add', 'edit', 'import_docx', 'import_html', 'import_pdf'] as $m) { dsF_ok(str_contains($rd("agent/modals/kb_article/kb_article_$m.php"), "clientAccessScopeSql('kb_category_client_id')"), "T6: kb_article_$m.php category pick-list is scoped"); }
foreach (['milestone_add', 'task_add'] as $m) { dsF_ok(str_contains($rd("agent/modals/project/$m.php"), 'enforceClientAccess(intval($row[\'project_client_id\']))'), "T6: $m.php checks the project's department"); }
$clients = $rd('agent/clients.php');
dsF_ok(substr_count($clients, '$access_permission_query AND client_type != ') === 1 && substr_count($clients, '$access_permission_query AND client_referral != ') === 1, 'T6: Industry and Referral filters list only accessible departments');
$GLOBALS['client_access_string'] = '1'; $GLOBALS['session_is_admin'] = false;
$r = $db->query("SELECT kb_category_id FROM kb_categories WHERE kb_category_archived_at IS NULL" . clientAccessScopeSql('kb_category_client_id') . " ORDER BY 1");
$ids = []; while ($x = $r->fetch_row()) { $ids[] = (int) $x[0]; }
dsF_ok($ids === [1, 2, 4], 'T6: the pop-up category query returns only global and own-department categories');
foreach (['kb_categories', 'user_client_permissions'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
