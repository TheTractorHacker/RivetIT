<?php
// IT-RT19 test preload: a CSV upload for import_contacts_csv (RT19_CSV = the file body), plus the level stub of rt12_stub_move.
require_once __DIR__ . '/rt12_stub_move.php';
$f = tempnam(sys_get_temp_dir(), 'rt19csv'); file_put_contents($f, (string) getenv('RT19_CSV'));
$_FILES = ['file' => ['tmp_name' => $f, 'name' => 'c.csv', 'size' => filesize($f), 'error' => 0]];
