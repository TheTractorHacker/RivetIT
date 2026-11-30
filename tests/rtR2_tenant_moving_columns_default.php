<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/* IT-RT2 IT-TENANT-8: a fresh install no longer lets every Tickets-Modify agent reorder the board columns; upgrades keep what installs already have. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$sql = (string) file_get_contents("$root/db.sql");
dsF_ok(preg_match('/`config_ticket_moving_columns` tinyint\(1\) NOT NULL DEFAULT 0,/', $sql) === 1, 'T8: db.sql defaults config_ticket_moving_columns to 0 (admin opt-in)');
$ajax = (string) file_get_contents("$root/agent/ajax.php");
dsF_ok(str_contains($ajax, 'empty($session_is_admin) && intval($config_ticket_moving_columns ?? 0) !== 1'), 'T8: the reorder endpoint still refuses non-admins when the switch is off');
// The upgrade step only ADDs the column on an install that lacks it (old behaviour, 1); it never UPDATEs an existing value.
$upd = (string) file_get_contents("$root/admin/database_updates.php");
dsF_ok(!preg_match('/UPDATE\s+`?settings`?\s+SET[^;]*config_ticket_moving_columns/i', $upd), 'T8: no migration rewrites config_ticket_moving_columns on existing installs');
dsF_done();
