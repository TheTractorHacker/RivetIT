<?php
/*
 * Demo data for the "AI and Remote MCP" guide page (Summit Ridge Manufacturing).
 * Example data, not a live connection: nothing here has talked to Claude or any AI tool.
 *
 *   RIVETIT_APP_DIR=/tmp/rivetit-user-guide-demo php docs/user-guide/tools/seed/98-mcp.php
 *
 * Turns Remote MCP on with the built-in sign-in, self-registration OFF (the recommended setup), trusts claude.ai
 * by its published identity, adds one hand-added app, and writes two connections (Priya Nair, Marcus Lee) plus
 * a few "mcp.tool_call" audit rows for Recent activity. No token value is stored: the token table stays empty.
 * Idempotent: our grants/clients are deleted and recreated; settings are upserts.
 */
$app = getenv('RIVETIT_APP_DIR') ?: '/tmp/rivetit-user-guide-demo';
chdir($app . '/scripts');
require_once $app . '/config.php';
require_once $app . '/functions.php';
mysqli_report(MYSQLI_REPORT_OFF);
require_once $app . '/includes/inc_set_timezone.php';

function q(string $sql) { global $mysqli; $r = mysqli_query($mysqli, $sql); if ($r === false) { fwrite(STDERR, mysqli_error($mysqli) . "\n$sql\n"); exit(1); } return $r; }
function one(string $sql) { $r = mysqli_fetch_row(q($sql)); return $r ? $r[0] : null; }

q("UPDATE settings SET config_module_enable_mcp = 1 WHERE company_id = 1");
foreach (['builtin_enabled' => '1', 'registration_enabled' => '0', 'cimd_mode' => 'hosts', 'cimd_hosts' => 'claude.ai'] as $k => $v) {
    q("INSERT INTO mcp_oauth_config (setting_key, setting_value) VALUES ('$k', '$v') ON DUPLICATE KEY UPDATE setting_value = '$v'");
}

$clients = [
    ['demo-claude-cimd-0001', 'Claude', '["https://claude.ai/api/mcp/auth_callback"]', 'metadata', 'https://claude.ai/oauth/mcp-oauth-client-metadata'],
    ['demo-toolhive-0001', 'ToolHive (added by an administrator)', '["http://localhost:8666/callback"]', 'manual', null],
];
q("DELETE FROM mcp_oauth_grants WHERE client_id IN ('demo-claude-cimd-0001','demo-toolhive-0001')");
q("DELETE FROM mcp_oauth_client_documents WHERE client_id IN ('demo-claude-cimd-0001','demo-toolhive-0001')");
q("DELETE FROM mcp_oauth_clients WHERE client_id IN ('demo-claude-cimd-0001','demo-toolhive-0001')");
$admin = (int) one("SELECT user_id FROM users WHERE user_email='alex.morgan@summitridge.example'");
foreach ($clients as [$id, $name, $uris, $type, $src]) {
    $n = mysqli_real_escape_string($mysqli, $name);
    q("INSERT INTO mcp_oauth_clients (client_id, client_name, redirect_uris, registration_type, created_by_user_id, last_used_at) VALUES ('$id', '$n', '$uris', '$type', $admin, UTC_TIMESTAMP() - INTERVAL 40 MINUTE)");
    if ($src) {
        $doc = mysqli_real_escape_string($mysqli, json_encode(['client_id' => $src, 'client_name' => 'Claude', 'redirect_uris' => ['https://claude.ai/api/mcp/auth_callback']]));
        q("INSERT INTO mcp_oauth_client_documents (client_id, source_url, document, fetched_at, expires_at) VALUES ('$id', '$src', '$doc', UTC_TIMESTAMP(), UTC_TIMESTAMP() + INTERVAL 1 DAY)");
    }
}
$grants = [['priya.nair', 'demo-claude-cimd-0001', 'g1', '3 DAY', '25 MINUTE'], ['marcus.lee', 'demo-toolhive-0001', 'g2', '9 DAY', '2 HOUR']];
foreach ($grants as [$em, $cid, $seed, $age, $used]) {
    $uid = (int) one("SELECT user_id FROM users WHERE user_email='$em@summitridge.example'");
    if (!$uid) { continue; }
    q("INSERT INTO mcp_oauth_grants (client_id, user_id, scope, resource, origin_code_hash, created_at, last_used_at, expires_at)
       VALUES ('$cid', $uid, 'mcp:read', 'https://localhost:8080/mcp', UNHEX(SHA2('demo-$seed', 256)), UTC_TIMESTAMP() - INTERVAL $age, UTC_TIMESTAMP() - INTERVAL $used, UTC_TIMESTAMP() + INTERVAL 170 DAY)");
}

// Recent activity: audit rows written through the app's own hash-chained writer.
if (class_exists('\ITFlow\Audit\AuditService') && !one("SELECT 1 FROM audit_events WHERE event_type='mcp.tool_call' AND summary LIKE 'MCP tool rivetit_%' LIMIT 1")) {
    $priya = (int) one("SELECT user_id FROM users WHERE user_email='priya.nair@summitridge.example'");
    foreach ([['rivetit_search_tickets', 'query="label printer"', 1], ['rivetit_get_ticket', 'ticket_id=1032', 2], ['rivetit_search_kb', 'query="VPN reset"', 3]] as [$tool, $args, $n]) {
        \ITFlow\Audit\AuditService::record('mcp.tool_call', $priya, 'mcp', $tool, 'read', "MCP tool $tool ($args): ok", ['tool' => $tool]);
    }
}
echo "98-mcp: done\n";
