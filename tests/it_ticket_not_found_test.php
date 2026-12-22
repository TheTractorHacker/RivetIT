<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/support/it_rt_d.php';
/* A ticket that does not exist and a ticket the person may not see get the same page with a 404, never a server error. Real agent pages over php -S on the scratch config. */
$root = dirname(__DIR__);
if (!is_file("$root/config.php") || !str_contains((string) file_get_contents("$root/config.php"), 'scratch')) { fwrite(STDERR, "Refusing: config.php must point at a scratch DB\n"); exit(2); }
$m = itrtDb();
$q = static function (string $sql) use ($m): void { mysqli_query($m, $sql) or exit("FAIL  fixture: " . mysqli_error($m) . "\n"); };
mysqli_query($m, "SET SESSION sql_mode=''");
$q("INSERT INTO settings (company_id) SELECT 1 FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM settings WHERE company_id = 1)");
$q("UPDATE settings SET config_login_key_required = 0, config_timezone = 'UTC' WHERE company_id = 1");
$clean = static function () use ($q): void {
    foreach (['users' => 'user_id', 'user_settings' => 'user_id', 'user_client_permissions' => 'user_id'] as $t => $c) { $q("DELETE FROM $t WHERE $c IN (990011, 990012)"); }
    $q('DELETE FROM user_role_permissions WHERE user_role_id = 990011'); $q('DELETE FROM user_roles WHERE role_id = 990011');
    $q('DELETE FROM tickets WHERE ticket_id IN (990001, 990002)'); $q('DELETE FROM clients WHERE client_id IN (990001, 990002)');
};
$clean();
$q("INSERT INTO clients SET client_id=990001, client_name='Own', client_currency_code='USD', client_net_terms=0");
$q("INSERT INTO clients SET client_id=990002, client_name='Other', client_currency_code='USD', client_net_terms=0");
$q("INSERT INTO user_roles SET role_id=990011, role_name='nf-tech', role_description='', role_is_admin=0");
$q("INSERT INTO user_role_permissions (user_role_id, module_id, user_role_permission_level) SELECT 990011, module_id, 2 FROM modules WHERE module_name IN ('module_support', 'module_client')");
$hash = password_hash('Agent-Pass-1234!', PASSWORD_DEFAULT);
foreach ([990011 => ['nf-admin', 3], 990012 => ['nf-tech', 990011]] as $uid => [$name, $role]) {
    $q("INSERT INTO users SET user_id=$uid, user_name='$name', user_email='$name@example.test', user_type=1, user_status=1, user_role_id=$role, user_auth_method='local', user_token='', user_password='$hash'");
    $q("INSERT INTO user_settings SET user_id=$uid");
}
$q('INSERT INTO user_client_permissions SET user_id=990012, client_id=990001');
foreach ([990001 => 990001, 990002 => 990002] as $t => $c) {
    $q("INSERT INTO tickets SET ticket_id=$t, ticket_prefix='NF-', ticket_number=$t, ticket_subject='NF subject $t', ticket_details='d', ticket_status=1, ticket_priority='Low', ticket_created_by=990011, ticket_client_id=$c");
}

[$port] = itrtStartServer('', [], $root);
$signIn = static function (string $email) use ($port): callable {
    $jar = tempnam(sys_get_temp_dir(), 'jar');
    $req = static function (string $path, ?array $post = null) use ($port, $jar): array {
        $ch = curl_init("http://127.0.0.1:$port$path");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_COOKIEJAR => $jar, CURLOPT_COOKIEFILE => $jar, CURLOPT_TIMEOUT => 120]);
        if ($post !== null) { curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post)); }
        $body = (string) curl_exec($ch);
        $r = [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body];
        curl_close($ch);
        return $r;
    };
    $req('/login.php');
    itrtOk($req('/login.php', ['login' => 1, 'email' => $email, 'password' => 'Agent-Pass-1234!'])[0] === 302, "$email signs in");
    return $req;
};
$message = "This ticket doesn't exist or you don't have access";
$notFound = static function (array $r, string $what) use ($message): void {
    [$code, $body] = $r;
    itrtOk($code === 404 && str_contains($body, $message) && str_contains($body, "href='tickets.php'") && !preg_match('/Fatal error|Uncaught|NF subject 990002/', $body), "$what: 404 with the not-found page (got $code)");
};
$admin = $signIn('nf-admin@example.test');
$notFound($admin('/agent/ticket.php?ticket_id=999999'), 'administrator, missing ticket');
[$code, $body] = $admin('/agent/ticket.php?ticket_id=990002');
itrtOk($code === 200 && str_contains($body, 'NF subject 990002'), "administrator sees an existing ticket (got $code)");
$tech = $signIn('nf-tech@example.test');
[$code, $body] = $tech('/agent/ticket.php?ticket_id=990001');
itrtOk($code === 200 && str_contains($body, 'NF subject 990001'), "technician sees a ticket of their department (got $code)");
$notFound($tech('/agent/ticket.php?ticket_id=999999'), 'technician, missing ticket');
$notFound($tech('/agent/ticket.php?ticket_id=990002'), "technician, another department's ticket");
$clean();
itrtDone();
