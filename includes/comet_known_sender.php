<?php
// IT-RT17: the Comet webhook's known-sender store (see comet_webhook.php). Rows of chat_kv, found by primary key.

/** IT-RT17: the known-sender store key (chat_kv.kv_key is 64 bytes): address bucket + exact address, hashed. */
function cometKnownSenderKey(string $ip): string
{
    $bin = @inet_pton($ip);
    $canon = $bin === false ? $ip : (string) inet_ntop($bin);

    return 'cks:' . substr(hash('sha256', rivetAddressBucket($canon)), 0, 16) . substr(hash('sha256', $canon), 0, 24);
}

/** IT-RT17: the known-sender row of this exact address (one primary-key lookup), or null: no row, older than 7 days, or the table is unavailable. @return ?array{seen:int,fails:int} */
function cometKnownSenderGet(\mysqli $db, string $ip): ?array
{
    try {
        $key = cometKnownSenderKey($ip);
        $stmt = $db->prepare('SELECT kv_value FROM chat_kv WHERE kv_key = ?');
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $val = null;
        $stmt->bind_result($val);
        $found = $stmt->fetch();
        $stmt->close();
        if (!$found) {
            return null;
        }
        $j = json_decode((string) $val, true);
        $seen = (int) ($j['seen'] ?? 0);
        if ($seen < time() - 604800) {
            return null;
        }
        $fails = (time() - (int) ($j['fstart'] ?? 0)) < 600 ? (int) ($j['fails'] ?? 0) : 0;

        return ['seen' => $seen, 'fails' => $fails];
    } catch (\Throwable $e) {
        return null;
    }
}

/** IT-RT17: a correct secret arrived from this exact address: (re)write its row (IT-RT18: the failure counter is RESET to 0 by a correct-secret refresh, at most once a day; wrong guesses never reach this function), and keep the store small (rows older than 8 days go, at most 400 rows). */
function cometKnownSenderTouch(\mysqli $db, string $ip): void
{
    try {
        $key = cometKnownSenderKey($ip);
        $val = json_encode(['seen' => time(), 'fails' => 0, 'fstart' => 0]);
        $stmt = $db->prepare("INSERT INTO chat_kv (kv_key, kv_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE kv_value = VALUES(kv_value), kv_updated_at = NOW()");
        if (!$stmt) {
            return;
        }
        $stmt->bind_param('ss', $key, $val);
        $stmt->execute();
        $stmt->close();
        @$db->query("DELETE FROM chat_kv WHERE kv_key LIKE 'cks:%' AND kv_updated_at < NOW() - INTERVAL 8 DAY");
        $n = @$db->query("SELECT COUNT(*) FROM chat_kv WHERE kv_key LIKE 'cks:%'");
        if ($n && (int) $n->fetch_row()[0] > 400) {
            @$db->query("DELETE FROM chat_kv WHERE kv_key LIKE 'cks:%' ORDER BY kv_updated_at ASC LIMIT 100");
        }
    } catch (\Throwable $e) { /* unknown stays unknown: the bucket brake applies */ }
}

/** IT-RT17: a WRONG secret from a known exact address: count it on its row (30 per 10 minutes; at 30 the row stops being written, the address is refused). */
function cometKnownSenderFail(\mysqli $db, string $ip): void
{
    try {
        $key = cometKnownSenderKey($ip);
        $stmt = $db->prepare('SELECT kv_value FROM chat_kv WHERE kv_key = ?');
        if (!$stmt) {
            return;
        }
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $val = null;
        $stmt->bind_result($val);
        $found = $stmt->fetch();
        $stmt->close();
        if (!$found) {
            return;
        }
        $j = json_decode((string) $val, true) ?: [];
        $fresh = (time() - (int) ($j['fstart'] ?? 0)) < 600;
        $fails = $fresh ? (int) ($j['fails'] ?? 0) : 0;
        if ($fails >= 30) {
            return;
        }
        $j['fails'] = $fails + 1;
        $j['fstart'] = $fresh ? (int) $j['fstart'] : time();
        $new = json_encode($j);
        $up = $db->prepare('UPDATE chat_kv SET kv_value = ? WHERE kv_key = ?');
        if ($up) {
            $up->bind_param('ss', $new, $key);
            $up->execute();
            $up->close();
        }
    } catch (\Throwable $e) { /* fail open here: the bucket brake still applies */ }
}
