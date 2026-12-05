<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT3 (#91): the shared "never the host's database server" check (tests/support/test_db_guard.php). Pure: it stats sockets, it never connects. */
require __DIR__ . '/dsF_lib.php';
putenv('RIVETIT_TEST_ALLOW_HOST_DB');   // make sure the override is not set for the assertions below
$real = null;
foreach (['/run/mysqld/mysqld.sock', '/var/run/mysqld/mysqld.sock', '/run/mysqld/mariadb.sock'] as $s) { if (@stat($s) !== false) { $real = $s; break; } }
if ($real !== null) {
    $tmp = sys_get_temp_dir() . '/rt3dbg_' . bin2hex(random_bytes(3)); mkdir($tmp);
    symlink($real, "$tmp/looks-private.sock");
    dsF_ok(rivetitTestHostDbReason('', $real) !== null, 'the host socket path itself is refused');
    dsF_ok(rivetitTestHostDbReason('', "$tmp/looks-private.sock") !== null, 'a symlink to the host socket is refused (compared by inode, not by name)');
    dsF_ok(rivetitTestHostDbReason('localhost', '', null, $real) !== null, 'localhost with no socket falls back to mysqli.default_socket: the host one is refused');
    exec('rm -rf ' . escapeshellarg($tmp));
} else {
    echo "NOTE  no host database socket on this machine: the socket-identity cases were not exercised\n";
}
$priv = sys_get_temp_dir() . '/rt3dbg_priv_' . bin2hex(random_bytes(3)) . '.sock';
$srv = @stream_socket_server('unix://' . $priv, $en, $es);
dsF_ok($srv !== false && rivetitTestHostDbReason('', $priv) === null, 'a private socket is accepted');
dsF_ok(rivetitTestHostDbReason('localhost', '', null, $priv) === null, 'localhost with mysqli.default_socket pointing at a private socket is accepted');
dsF_ok(rivetitTestHostDbReason('localhost', '', null, '') !== null, 'localhost with no socket and no default socket is refused (it would reach the host)');
foreach (['127.0.0.1', '127.1', '2130706433', '0x7f.1', '::1', '[::1]', '0.0.0.0', 'localhost.', 'ip6-localhost'] as $h) {
    dsF_ok(rivetitTestHostDbReason($h, '', 3306) !== null, "loopback host '$h' on 3306 is the host server");
}
dsF_ok(rivetitTestHostDbReason('127.0.0.1', '', 33306) === null, 'a loopback host on a private port is accepted');
dsF_ok(rivetitTestHostDbReason('db.test.example', '', 3306) === null, 'another host is accepted');
putenv('RIVETIT_TEST_ALLOW_HOST_DB=1');
dsF_ok(rivetitTestHostDbReason('127.0.0.1', '', 3306) === null, 'RIVETIT_TEST_ALLOW_HOST_DB=1 says it out loud and lets it through');
putenv('RIVETIT_TEST_ALLOW_HOST_DB');
if (is_resource($srv)) { fclose($srv); @unlink($priv); }
// the three helpers use it
foreach (['tests/dsF_lib.php', 'tests/support/it_rt_d.php', 'tests/i34_bootstrap.php'] as $f) {
    dsF_ok(str_contains((string) file_get_contents(dirname(__DIR__) . '/' . $f), 'rivetitTestRequirePrivateDb'), "$f goes through the shared check");
}
dsF_done();
