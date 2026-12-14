<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT2 MEDIUM 6 (IT-RMM-4): a technician restricted to some clients may not create, overwrite, delete or import the shared legacy scripts.
 * Runs the real POST block of agent/rmm_scripts.php (extracted) and the real rivetRmmLegacyScriptWriteBlocked() against the scratch DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$mysqli = dsF_db();
// The worktree has no vendor/: load RivetCore's own classes from the shared Core checkout (read only), or skip with a clear message.
require_once __DIR__ . '/support/core_src.php';
$coreSrc = rivetTestCoreSrc();   // IT-RT3: the vendored Core first, never a different dev checkout when vendor/ has one
if ($coreSrc === null) { echo "SKIP  RivetCore sources not found (vendor/rivet/rivet-core, RIVET_CORE_SRC or the dev checkout) - NOT a pass\n"; exit(77); }   // IT-RT9: 77 = SKIPPED, not passed
spl_autoload_register(static function (string $c) use ($coreSrc): void { if (str_starts_with($c, 'RivetCore\\')) { $f = $coreSrc . '/' . str_replace('\\', '/', substr($c, 10)) . '.php'; if (is_file($f)) { require $f; } } });
spl_autoload_register(static function (string $c) use ($root): void { if (str_starts_with($c, 'ITFlow\\')) { $f = $root . '/src/' . str_replace('\\', '/', substr($c, 7)) . '.php'; if (is_file($f)) { require $f; } } });
require_once $root . '/includes/event_bus.php';
require_once $root . '/includes/module_access.php';
dsF_load_function($root . '/includes/rmm_bootstrap.php', 'rivetRmmLegacyScriptWriteBlocked');

foreach (['rmm_scripts', 'user_client_permissions'] as $t) { $mysqli->query("DELETE FROM $t"); }
$mysqli->query("DELETE FROM users WHERE user_id IN (9101, 9102, 9103)");
$mysqli->query("DELETE FROM user_roles WHERE role_id IN (9101, 9102)");
$mysqli->query("INSERT INTO user_roles SET role_id = 9101, role_name = 'rt2admin', role_is_admin = 1");
$mysqli->query("INSERT INTO user_roles SET role_id = 9102, role_name = 'rt2tech', role_is_admin = 0");
foreach ([[9101, 9101, 'a@x.test'], [9102, 9102, 'b@x.test'], [9103, 9102, 'c@x.test']] as [$id, $role, $mail]) {
    $mysqli->query("INSERT INTO users SET user_id = $id, user_name = 'u$id', user_email = '$mail', user_password = 'x', user_role_id = $role");
}
$mysqli->query("INSERT INTO user_client_permissions SET user_id = 9102, client_id = 1");   // 9102 restricted to client 1; 9103 has no rows
dsF_ok(rivetRmmLegacyScriptWriteBlocked($mysqli, 9102) === true, 'restricted technician is blocked');
dsF_ok(rivetRmmLegacyScriptWriteBlocked($mysqli, 9103) === false, 'technician with no restriction rows is not blocked');
dsF_ok(rivetRmmLegacyScriptWriteBlocked($mysqli, 9101) === false, 'admin is not blocked');
dsF_ok(rivetRmmLegacyScriptWriteBlocked($mysqli, 0) === true, 'no user: blocked');

// the page's real POST block
$src = (string) file_get_contents($root . '/agent/rmm_scripts.php');
$a = strpos($src, '// Handle add/edit/delete'); $b = strpos($src, '// Build scripts query');
$block = substr($src, $a, $b - $a);
dsF_ok(str_contains($block, 'rivetRmmLegacyScriptWriteBlocked'), 'the page calls the guard');
const RIVET_RMM_SCR_LEGACY_PAGE = 'rmm_scripts.php';
$flashes = [];
function validateCSRFToken($t) { return true; }
function enforceUserPermission($m, $l = 1) { return true; }
function flash_alert(string $m, string $t = 'success'): void { $GLOBALS['flashes'][] = $t . ':' . $m; }
class RtRedirect extends Exception {}
function redirect($u = null) { throw new RtRedirect(); }
function logAction(...$a) {}
function sanitizeInput($v) { global $mysqli; return mysqli_real_escape_string($mysqli, trim((string) $v)); }
function rivetRmmAutoPerm($m, $u) { return ['admin' => true]; }
function rivetRmmScrImportLegacy($ctx, $m, $ids, $risk) { $GLOBALS['imported'] = true; return ['created' => 1, 'skipped' => 0, 'failed' => []]; }
$scripts_library_on = true; $session_name = 'tester'; $rt_import_called = false;
$act = function (int $uid, array $post) use ($block, $mysqli): string {
    $session_user_id = $uid; $session_name = 'tester'; $scripts_library_on = true;
    $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = $post + ['csrf_token' => 't'];
    $GLOBALS['flashes'] = []; $GLOBALS['imported'] = false;
    try { eval($block); } catch (RtRedirect $e) {}
    return implode('|', $GLOBALS['flashes']);
};
$mysqli->query("INSERT INTO rmm_scripts SET id = 1, name = 'shared', category = 'Maintenance', script_body = 'echo orig', script_type = 'powershell'");
$count = fn () => (int) $mysqli->query("SELECT COUNT(*) c FROM rmm_scripts")->fetch_assoc()['c'];
$body = fn () => (string) $mysqli->query("SELECT script_body b FROM rmm_scripts WHERE id = 1")->fetch_assoc()['b'];
// restricted technician (9102)
$act(9102, ['save_script' => 1, 'script_id' => 0, 'name' => 'evil', 'category' => 'x', 'description' => '', 'script_type' => 'powershell', 'script_body' => 'calc']);
dsF_ok($count() === 1, 'restricted: CREATE refused');
$act(9102, ['save_script' => 1, 'script_id' => 1, 'name' => 'shared', 'category' => 'x', 'description' => '', 'script_type' => 'powershell', 'script_body' => 'calc']);
dsF_ok($body() === 'echo orig', 'restricted: OVERWRITE refused');
$f = $act(9102, ['delete_script' => 1, 'script_id' => 1]);
dsF_ok($count() === 1 && str_contains($f, 'restricted'), 'restricted: DELETE refused, with a message');
$act(9102, ['import_legacy' => 1, 'ids' => [1]]);
dsF_ok($GLOBALS['imported'] === false, 'restricted: IMPORT into the library refused');
// unrestricted users still work
$act(9103, ['save_script' => 1, 'script_id' => 0, 'name' => 'ok1', 'category' => 'x', 'description' => '', 'script_type' => 'powershell', 'script_body' => 'echo hi']);
dsF_ok($count() === 2, 'unrestricted technician: create still works');
$act(9101, ['save_script' => 1, 'script_id' => 1, 'name' => 'shared', 'category' => 'x', 'description' => '', 'script_type' => 'powershell', 'script_body' => 'echo new']);
dsF_ok($body() === 'echo new', 'admin: overwrite still works');
$act(9101, ['import_legacy' => 1, 'ids' => [1]]);
dsF_ok($GLOBALS['imported'] === true, 'admin: import still works');
$act(9101, ['delete_script' => 1, 'script_id' => 1]);
dsF_ok($count() === 1, 'admin: delete still works');
// the sync-from-RMM handler carries the same guard before it writes
$sync = (string) file_get_contents($root . '/agent/post/rmm_sync.php');
$p1 = strpos($sync, "'sync_scripts'"); $p2 = strpos($sync, 'rivetRmmLegacyScriptWriteBlocked', $p1); $p3 = strpos($sync, 'INSERT INTO rmm_scripts', $p1);
dsF_ok($p1 !== false && $p2 !== false && $p2 < $p3, 'sync_scripts: guard runs before the first write');
foreach (['rmm_scripts', 'user_client_permissions'] as $t) { $mysqli->query("DELETE FROM $t"); }
$mysqli->query("DELETE FROM users WHERE user_id IN (9101, 9102, 9103)"); $mysqli->query("DELETE FROM user_roles WHERE role_id IN (9101, 9102)");
// IT-RT3: the page does not offer controls the server will refuse (Sync, New, Edit, Delete, Import, the edit modal), and says why
dsF_ok(str_contains($src, '$legacy_write_blocked = rivetRmmLegacyScriptWriteBlocked($mysqli, (int) $session_user_id);'), 'page: computes the blocked state once');
dsF_ok(preg_match('/\$legacy_can_write = !\$legacy_write_blocked && .*canWriteBodies/', $src) === 1 && str_contains($src, '<?php if ($legacy_can_write): ?>'), 'page: Sync and New Script need the write rights AND not blocked');
dsF_ok(str_contains($src, '$legacy_can_import = !$legacy_write_blocked &&'), 'page: the import form is hidden when blocked');
dsF_ok(preg_match('/<\?php if \(\$legacy_can_write\): \?>\s*<button class="btn btn-xs btn-outline-secondary me-1 js-edit-script.*?name="delete_script".*?<\?php endif; \?>/s', $src) === 1, 'page: per-row Edit and Delete are inside the write-allowed branch (IT-RT4: $legacy_can_write, so a below-write-level user does not see controls that 403)');
dsF_ok(preg_match('/<\?php if \(\$legacy_can_write\): \?>\s*<!-- Script Add\/Edit Modal -->.*?<\?php endif; \?>\s*<!-- Script Preview Modal -->/s', $src) === 1, 'page: the edit modal is not rendered without write rights');
dsF_ok(str_contains($src, 'id="legacy-write-note"'), 'page: a one-line note explains who manages the shared scripts');
dsF_ok(str_contains($block, 'rivetRmmLegacyScriptWriteBlocked'), 'server-side guard is kept');
dsF_done();
