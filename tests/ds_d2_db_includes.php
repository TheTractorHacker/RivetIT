<?php
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
require_once __DIR__ . '/support/redis_isolation.php';   // RR2-3: never reach the live Redis from this process or its children
/*
 * IT-DS-138 (admin-only task-reminder fallback), 142 / 143 (revoked sessions stay revoked), 139 / 144 (Redis channel
 * namespace and SSE slot cap, no Redis server needed). Needs a THROWAWAY schema-only DB:
 *   RIVETIT_TEST_DB=1 RIVETIT_TEST_DB_NAME=...scratch... RIVETIT_TEST_DB_USER=... RIVETIT_TEST_DB_PASS=... php tests/ds_d2_db_includes.php
 */
if (getenv('RIVETIT_TEST_DB') !== '1') exit(2);
if (!preg_match('/scratch|test/i', (string) getenv('RIVETIT_TEST_DB_NAME'))) { fwrite(STDERR, "Refusing: DB name must contain scratch/test\n"); exit(2); }
$mysqli = new mysqli('localhost', getenv('RIVETIT_TEST_DB_USER'), getenv('RIVETIT_TEST_DB_PASS'), getenv('RIVETIT_TEST_DB_NAME'));
$mysqli->set_charset('utf8mb4');
$database = getenv('RIVETIT_TEST_DB_NAME');
date_default_timezone_set('UTC');
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$fails = 0;
$ok = function (bool $c, string $l) use (&$fails) { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; if (!$c) $fails++; };
$q = fn(string $s) => $mysqli->query($s);

// ---- IT-DS-138 ----
$calls = [];
function notifyUser($uid, $type, $details, $action, $client, $ent) { global $calls; $calls[] = ['user', (int) $uid]; }
function appNotify(...$a) { global $calls; $calls[] = ['all']; }
function getFieldById($t, $id, $f) { global $mysqli; return mysqli_fetch_row(mysqli_query($mysqli, "SELECT $f FROM $t WHERE " . rtrim($t, "s") . "_id = " . (int) $id))[0] ?? null; }
require $root . '/includes/project_tasks.php';
foreach (['tasks', 'projects', 'users', 'user_roles', 'user_sessions', 'remember_tokens'] as $t) { $q("DELETE FROM $t"); }
$q("INSERT INTO user_roles SET role_name='Adm', role_is_admin=1");  $admRole = $mysqli->insert_id;
$q("INSERT INTO user_roles SET role_name='Tech', role_is_admin=0"); $techRole = $mysqli->insert_id;
$q("INSERT INTO users SET user_name='a', user_email='a@x.test', user_password='x', user_role_id=$admRole, user_type=1, user_status=1"); $admin = $mysqli->insert_id;
$q("INSERT INTO users SET user_name='t', user_email='t@x.test', user_password='x', user_role_id=$techRole, user_type=1, user_status=1");
$q("INSERT INTO projects SET project_name='P', project_client_id=0");  $pid = $mysqli->insert_id;
$q("INSERT INTO tasks SET task_name='orphan', task_project_id=$pid, task_reminder_at=NOW() - INTERVAL 1 HOUR");
$n = projectTaskProcessReminders($mysqli);
$ok($n === 1, 'IT-DS-138 the unassigned-task reminder was delivered');
$ok($calls === [['user', (int) $admin]], 'IT-DS-138 only the administrator was notified (no broadcast to every agent)');

// ---- IT-DS-142 / 143 ----
require $root . '/includes/security_sessions.php';
$q("INSERT INTO settings (company_id, config_current_database_version) VALUES (1,'0') ON DUPLICATE KEY UPDATE company_id=1");
@session_start();
$_SESSION = ['logged' => true, 'user_id' => $admin];
$ip = 1;
secSessionStart($mysqli, $admin);
$row = (int) $_SESSION['sec_row'];
$ok($row > 0 && secSessionTrack($mysqli, $admin, false) === true, 'IT-DS-142 fresh session tracks fine');
$q("DELETE FROM user_sessions WHERE session_row_id = $row");   // the nightly purge removed a revoked row
$ok(secSessionTrack($mysqli, $admin, false) === false, 'IT-DS-142 a session whose row is gone is NOT silently re-registered');
$ok((int) $q("SELECT COUNT(*) FROM user_sessions WHERE session_user_id = $admin")->fetch_row()[0] === 0, 'IT-DS-142 no new row was created');

$_SESSION = ['logged' => true, 'user_id' => $admin];
$token = bin2hex(random_bytes(16));
$_COOKIE['rememberme'] = $token;
$q("INSERT INTO remember_tokens SET remember_token_token='" . hash('sha256', $token) . "', remember_token_user_id=$admin");
$q("INSERT INTO remember_tokens SET remember_token_token='" . hash('sha256', 'other-device') . "', remember_token_user_id=$admin");
secSessionStart($mysqli, $admin);
$row = (int) $_SESSION['sec_row'];
secSessionRevoke($mysqli, $admin, $row);
$_SESSION['logged'] = true; $_SESSION['user_id'] = $admin;
$ok(secSessionEnforce($mysqli) === false, 'IT-DS-143 the revoked session is ended');
$left = $q("SELECT remember_token_token FROM remember_tokens WHERE remember_token_user_id = $admin")->fetch_all(MYSQLI_NUM);
$ok(count($left) === 1 && $left[0][0] === hash('sha256', 'other-device'), 'IT-DS-143 this device\'s remember-me token is deleted, other devices keep theirs');

// ---- IT-DS-139 / 144 (pure) ----
require $root . '/includes/redis_channels.php';
$c1 = redisChannel('ticket.5');
$ok(str_starts_with($c1, 'rivet:') && str_ends_with($c1, ':ticket.5') && $c1 !== 'ticket.5', 'IT-DS-139 channels carry a namespace');
$ok(redisChannel('user.5.notifications') !== redisChannel('ticket.5') && redisChannel('ticket.5') === $c1, 'IT-DS-139 stable and distinct per channel');
class FakeRedis extends \Predis\Client {
    public array $v = [];
    public function __construct() {}
    public function incr($k) { return $this->v[$k] = ($this->v[$k] ?? 0) + 1; }
    public function decr($k) { return $this->v[$k] = ($this->v[$k] ?? 0) - 1; }
    public function expire($k, $t) { return 1; }
    public function del($k) { foreach ((array) $k as $x) unset($this->v[$x]); return 1; }
}
$r = new FakeRedis();
$keys = [];
for ($i = 0; $i < 6; $i++) { $keys[] = sseAcquireSlot($r, 'u5', 6); }
$ok(!in_array(null, $keys, true), 'IT-DS-144 six streams are allowed');
$ok(sseAcquireSlot($r, 'u5', 6) === null, 'IT-DS-144 the seventh is refused');
$ok(array_sum($r->v) === 6, 'IT-DS-144 a refused attempt does not leave the counter raised');
sseReleaseSlot($r, $keys[0]);
$ok(sseAcquireSlot($r, 'u5', 6) !== null, 'IT-DS-144 releasing frees a slot');
$ok(sseAcquireSlot($r, 'u6', 6) !== null, 'IT-DS-144 the cap is per principal');

echo $fails === 0 ? "ALL PASS\n" : "$fails FAILED\n";
exit($fails === 0 ? 0 : 1);
