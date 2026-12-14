<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT IT-DELTA-8 (regression; already fixed on the base by IT-DS-18): KB live search, global search and the KB list are department
 * scoped and the body search is not a LIKE-wildcard oracle. Runs the real scope helpers against the scratch DB. */
require __DIR__ . '/rtB_lib.php';
$root = dirname(__DIR__);
$db = dsF_db(); $mysqli = $db;
rtB_load_functions($root . '/functions.php', ['clientAccessScopeSql']);
require_once $root . '/includes/kb_search_scope.php';
$db->query("DELETE FROM kb_articles");
$db->query("INSERT INTO kb_articles SET kb_article_id = 1, kb_article_title = 'Alpha VPN', kb_article_content_raw = 'alpha body', kb_article_client_id = 1");
$db->query("INSERT INTO kb_articles SET kb_article_id = 2, kb_article_title = 'Bravo VPN', kb_article_content_raw = 'vpn psk is zq81x', kb_article_client_id = 2");
$db->query("INSERT INTO kb_articles SET kb_article_id = 3, kb_article_title = 'Shared', kb_article_content_raw = 'global note', kb_article_client_id = 0");
// This is the exact query shape agent/ajax.php and agent/global_search.php run.
$search = function (string $raw, string $access, bool $admin) use ($db, $mysqli): array {
    $GLOBALS['client_access_string'] = $access; $GLOBALS['session_is_admin'] = $admin;
    $like = kbLikeTerm($mysqli, $raw); $scope = kbArticleScopeSql('kb_articles.kb_article_client_id'); $t = mysqli_real_escape_string($mysqli, $raw);
    $r = $db->query("SELECT kb_article_id FROM kb_articles WHERE kb_article_archived_at IS NULL $scope AND (kb_article_title LIKE '%$t%' OR kb_article_content_raw LIKE '%$like%') ORDER BY 1");
    $ids = []; while ($x = $r->fetch_row()) { $ids[] = (int) $x[0]; } return $ids;
};
dsF_ok($search('VPN', '1', false) === [1], 'D8: restricted agent search for "VPN" returns only own-department articles (no Bravo title)');
dsF_ok($search('psk is zq', '1', false) === [], 'D8: body of a foreign-department article is not matchable');
dsF_ok($search('vpn psk is z_81x', '1', false) === [] && $search('%', '1', false) === [1, 3], 'D8: LIKE wildcards are literal (no pattern oracle) and results stay scoped');
dsF_ok($search('VPN', '1', true) === [1, 2] && $search('VPN', '', false) === [1, 2], 'D8: admin and unrestricted agents still see every department');
foreach (['agent/ajax.php', 'agent/global_search.php'] as $f) { dsF_ok(str_contains((string) file_get_contents("$root/$f"), "kbArticleScopeSql('kb_articles.kb_article_client_id')"), "D8: $f uses the department scope"); }
$kbl = (string) file_get_contents("$root/agent/kb_articles.php");
dsF_ok(str_contains($kbl, "clientAccessScopeSql('kb_articles.kb_article_client_id')") && str_contains($kbl, 'enforceClientAccess($filter_client_id)'), 'D8: the KB list scopes the unfiltered view and checks filter_client_id');
$db->query("DELETE FROM kb_articles");
dsF_done();
