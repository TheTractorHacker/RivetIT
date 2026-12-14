<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT2 IT-TENANT-6: an article cannot be filed under another department's category; editing never wipes a category the agent cannot see;
 * project pickers and the category join are department scoped (scratch DB). */
require __DIR__ . '/rtB_lib.php';
$root = dirname(__DIR__);
$db = dsF_db(); $mysqli = $db;
require_once $root . '/includes/access_guard.php';
foreach (['kb_categories', 'user_client_permissions'] as $t) { $db->query("DELETE FROM $t"); }
$db->query("INSERT INTO kb_categories SET kb_category_id = 1, kb_category_name = 'own', kb_category_client_id = 1");
$db->query("INSERT INTO kb_categories SET kb_category_id = 2, kb_category_name = 'foreign', kb_category_client_id = 2");
$db->query("INSERT INTO kb_categories SET kb_category_id = 3, kb_category_name = 'global', kb_category_client_id = 0");
$db->query("INSERT INTO user_client_permissions SET user_id = 5, client_id = 1");
$r = fn(int $posted, int $cur = 0, int $uid = 5, bool $adm = false) => kbArticleCategoryResolve($db, $uid, $adm, $posted, $cur);
dsF_ok($r(1) === 1 && $r(3) === 3 && $r(0) === 0, 'T6: own, global and no category are accepted');
dsF_ok($r(2) === null, 'T6: another department category is refused');
dsF_ok($r(99) === null, 'T6: an unknown category is refused');
dsF_ok($r(0, 2) === 2, 'T6: edit with a hidden current category keeps it (posted 0 does not uncategorise)');
dsF_ok($r(2, 2) === 2, 'T6: posting the hidden current category back unchanged is allowed');
dsF_ok($r(1, 2) === 1, 'T6: moving an article from a hidden category to an own one works');
dsF_ok($r(0, 1) === 0, 'T6: clearing a visible category still works');
dsF_ok($r(2, 0, 1, true) === 2 && $r(2, 0, 6) === 2, 'T6: admin and an unrestricted agent may use any category');
$src = fn(string $f) => (string) file_get_contents("$root/$f");
dsF_ok(substr_count($src('agent/post/kb_article.php'), 'kbArticleCategoryResolve(') === 5, 'T6: add, three imports and edit all resolve the category');
foreach (['agent/tickets.php', 'agent/modals/client/client_bulk_add_ticket.php', 'agent/modals/asset/asset_bulk_add_ticket.php', 'agent/modals/ticket/ticket_bulk_add_project.php'] as $f) {
    dsF_ok(str_contains($src($f), "clientAccessScopeSql('project_client_id')"), "T6: $f scopes the project list");
}
dsF_ok(str_contains($src('agent/kb_articles.php'), "clientAccessScopeSql('kb_categories.kb_category_client_id')") && substr_count($src('api/v1/kb.php'), "api_client_scope_sql('kb_categories.kb_category_client_id')") === 2, 'T6: the KB list and API do not join a category of another department');
// the scoped project list really hides the foreign project
rtB_load_functions($root . '/functions.php', ['clientAccessScopeSql']);
$db->query("DELETE FROM projects");
$db->query("INSERT INTO projects SET project_id = 1, project_name = 'A', project_client_id = 1");
$db->query("INSERT INTO projects SET project_id = 2, project_name = 'ZQB_project', project_client_id = 2");
$GLOBALS['client_access_string'] = '1'; $GLOBALS['session_is_admin'] = false;
$names = array_column($db->query("SELECT project_name FROM projects WHERE project_archived_at IS NULL" . clientAccessScopeSql('project_client_id'))->fetch_all(MYSQLI_ASSOC), 'project_name');
dsF_ok($names === ['A'], 'T6: scoped project query hides the other department project');
$db->query("DELETE FROM projects"); foreach (['kb_categories', 'user_client_permissions'] as $t) { $db->query("DELETE FROM $t"); }
dsF_done();
