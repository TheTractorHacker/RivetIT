<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)
/* IR26: the asset / contact pop-ups list only credentials of the asset's / contact's own department. Runs the REAL query text taken from each modal against a scratch DB. */
require __DIR__ . '/dsF_lib.php';
$root = dirname(__DIR__);
$db = dsF_db();
$db->query('DELETE FROM credentials');
$db->query("INSERT INTO credentials SET credential_id = 1, credential_name = 'own-dept', credential_client_id = 1, credential_asset_id = 5, credential_contact_id = 7");
$db->query("INSERT INTO credentials SET credential_id = 2, credential_name = 'other-dept', credential_client_id = 2, credential_asset_id = 5, credential_contact_id = 7");
$grab = static function (string $file, string $var) use ($root): string {
    $src = (string) file_get_contents("$root/$file");
    if (!preg_match('/\\$' . $var . ' = mysqli_query\(\\$mysqli, "(.*?)"\);/s', $src, $m)) { throw new RuntimeException("query $var not found in $file"); }
    return $m[1];
};
$names = static function (string $sql) use ($db): array {
    $r = $db->query($sql);
    if (!$r) { throw new RuntimeException($db->error . ' :: ' . $sql); }
    $out = []; while ($row = $r->fetch_assoc()) { $out[] = $row['credential_name']; } sort($out); return $out;
};
$asset = strtr($grab('agent/modals/asset/asset_details.php', 'sql_related_credentials'), ['$asset_id' => '5', '$client_id' => '1']);
dsF_ok($names($asset) === ['own-dept'], 'asset pop-up: only the asset\'s department credentials (' . implode(',', $names($asset)) . ')');
$contact = strtr($grab('agent/modals/contact/contact_details.php', 'sql_related_credentials'), ['$contact_id' => '7', '$client_id' => '1']);
dsF_ok($names($contact) === ['own-dept'], 'contact pop-up: only the contact\'s department credentials (' . implode(',', $names($contact)) . ')');
dsF_ok(!str_contains($asset . $contact, 'other'), 'sanity');
$db->query('DELETE FROM credentials');
dsF_done();
