<?php
declare(strict_types=1);

/**
 * Authenticated encryption for deploy/backup.sh archives (IT-DS-8). Encrypt-then-MAC, streamed, no requires: root runs it, so it loads nothing.
 *
 *   php backup_ae.php encrypt PASSFILE IN OUT [ITERATIONS]
 *   php backup_ae.php verify  PASSFILE IN            exit 0 authentic, 3 not this format (legacy openssl archive), 4 authentication failed, 5 truncated/malformed
 *   php backup_ae.php decrypt PASSFILE IN OUT        verifies the whole file BEFORE writing a byte, and again while decrypting
 *
 * The passphrase is read from PASSFILE (first line), never from argv or the environment.
 * Format v2: "RIVETIT-BACKUP-AE2\n" | salt(16) | iv(16) | iterations(u32 BE) | AES-256-CBC ciphertext (PKCS#7) | HMAC-SHA256(32)
 * The tag covers everything before it (magic, salt, iv, iterations, ciphertext). Keys: master = PBKDF2-HMAC-SHA256(passphrase, salt, iterations),
 * then HKDF-SHA256 with distinct info strings for the encryption key and the MAC key, so the two keys are independent.
 */
const MAGIC = "RIVETIT-BACKUP-AE2\n";
const CHUNK = 1048576;
const MIN_ITER = 100000;
const MAX_ITER = 10000000;

function fail(int $code, string $msg): never
{
    fwrite(STDERR, $msg . "\n");
    exit($code);
}

/** @return array{0:string,1:string} [encKey, macKey] */
function keys(string $passfile, string $salt, int $iter): array
{
    $raw = @file_get_contents($passfile);
    if ($raw === false) {
        fail(2, 'cannot read the passphrase file');
    }
    $nl = strpos($raw, "\n");
    $pass = rtrim($nl === false ? $raw : substr($raw, 0, $nl), "\r");
    if ($pass === '') {
        fail(2, 'empty passphrase');
    }
    $master = hash_pbkdf2('sha256', $pass, $salt, $iter, 32, true);
    return [hash_hkdf('sha256', $master, 32, 'rivetit-backup-enc-v2', $salt), hash_hkdf('sha256', $master, 32, 'rivetit-backup-mac-v2', $salt)];
}

/** Parse + authenticate. Returns [header fields, ciphertext length]; exits with 3/4/5 on any problem. The handle is left at the ciphertext start. */
function authenticate($in, string $passfile): array
{
    $st = fstat($in);
    $size = (int) ($st['size'] ?? 0);
    $head = strlen(MAGIC) + 16 + 16 + 4;
    $magic = fread($in, strlen(MAGIC));
    if ($magic !== MAGIC) {
        fail(3, 'not an authenticated RivetIT backup archive (legacy openssl format or unknown file)');
    }
    if ($size < $head + 16 + 32) {
        fail(5, 'archive is truncated');
    }
    $salt = (string) fread($in, 16);
    $iv = (string) fread($in, 16);
    $iter = unpack('N', (string) fread($in, 4))[1];
    if ($iter < MIN_ITER || $iter > MAX_ITER) {
        fail(5, 'archive header is malformed (iteration count out of range)');
    }
    $ctLen = $size - $head - 32;
    if ($ctLen <= 0 || $ctLen % 16 !== 0) {
        fail(5, 'archive is truncated or malformed (ciphertext length)');
    }
    [$encKey, $macKey] = keys($passfile, $salt, $iter);
    $h = hash_init('sha256', HASH_HMAC, $macKey);
    hash_update($h, MAGIC . $salt . $iv . pack('N', $iter));
    for ($left = $ctLen; $left > 0;) {
        $b = fread($in, min(CHUNK, $left));
        if ($b === false || $b === '') {
            fail(5, 'archive is truncated');
        }
        hash_update($h, $b);
        $left -= strlen($b);
    }
    $tag = (string) fread($in, 32);
    if (strlen($tag) !== 32 || !hash_equals(hash_final($h, true), $tag)) {
        fail(4, 'AUTHENTICATION FAILED: the archive was modified, is truncated, or the passphrase is wrong. Nothing was decrypted.');
    }
    fseek($in, $head);
    return [$encKey, $macKey, $salt, $iv, $iter, $ctLen];
}

$mode = $argv[1] ?? '';
$passfile = $argv[2] ?? '';
$inPath = $argv[3] ?? '';
if (!in_array($mode, ['encrypt', 'verify', 'decrypt'], true) || $passfile === '' || $inPath === '') {
    fail(2, 'usage: backup_ae.php encrypt|verify|decrypt PASSFILE IN [OUT]');
}
$in = @fopen($inPath, 'rb');
if ($in === false) {
    fail(2, 'cannot open the input file');
}

if ($mode === 'verify') {
    authenticate($in, $passfile);
    exit(0);
}

$outPath = $argv[4] ?? '';
if ($outPath === '') {
    fail(2, 'missing OUT');
}

if ($mode === 'encrypt') {
    $iter = isset($argv[5]) ? (int) $argv[5] : 600000;
    if ($iter < MIN_ITER || $iter > MAX_ITER) {
        fail(2, 'iterations out of range');
    }
    $salt = random_bytes(16);
    $iv = random_bytes(16);
    [$encKey, $macKey] = keys($passfile, $salt, $iter);
    $out = @fopen($outPath, 'xb');
    if ($out === false) {
        fail(2, 'cannot create the output file (it must not exist)');
    }
    $h = hash_init('sha256', HASH_HMAC, $macKey);
    $hdr = MAGIC . $salt . $iv . pack('N', $iter);
    fwrite($out, $hdr);
    hash_update($h, $hdr);
    $buf = '';
    $cur = $iv;
    $emit = static function (string $plain, bool $final) use (&$cur, $encKey, $out, $h): void {
        if ($final) {
            $pad = 16 - (strlen($plain) % 16);
            $plain .= str_repeat(chr($pad), $pad);
        }
        if ($plain === '') {
            return;
        }
        $ct = openssl_encrypt($plain, 'aes-256-cbc', $encKey, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $cur);
        if ($ct === false) {
            fail(2, 'encryption failed');
        }
        $cur = substr($ct, -16);
        hash_update($h, $ct);
        fwrite($out, $ct);
    };
    while (!feof($in)) {
        $r = fread($in, CHUNK);
        if ($r === false) {
            fail(2, 'read error');
        }
        $buf .= $r;
        $n = intdiv(strlen($buf), 16) * 16;
        if ($n >= CHUNK) {
            $emit(substr($buf, 0, $n), false);
            $buf = substr($buf, $n);
        }
    }
    $n = intdiv(strlen($buf), 16) * 16;
    $emit(substr($buf, 0, $n), false);
    $emit(substr($buf, $n), true);
    fwrite($out, hash_final($h, true));
    if (!fclose($out)) {
        fail(2, 'write error');
    }
    exit(0);
}

// decrypt: authenticate the whole file first, then decrypt from the SAME open descriptor and re-check the tag while doing it.
[$encKey, $macKey, $salt, $iv, $iter, $ctLen] = authenticate($in, $passfile);
$out = @fopen($outPath, 'xb');
if ($out === false) {
    fail(2, 'cannot create the output file (it must not exist)');
}
$h = hash_init('sha256', HASH_HMAC, $macKey);
hash_update($h, MAGIC . $salt . $iv . pack('N', $iter));
$cur = $iv;
$left = $ctLen;
$prev = '';   // hold back the last block: it carries the padding
while ($left > 0) {
    $b = (string) fread($in, min(CHUNK, $left));
    if ($b === '') {
        @unlink($outPath);
        fail(5, 'archive changed while being read');
    }
    $left -= strlen($b);
    hash_update($h, $b);
    $plain = openssl_decrypt($b, 'aes-256-cbc', $encKey, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $cur);
    if ($plain === false) {
        @unlink($outPath);
        fail(5, 'decryption failed');
    }
    $cur = substr($b, -16);
    fwrite($out, $prev);
    $prev = $plain;
}
$tag = (string) fread($in, 32);
if (!hash_equals(hash_final($h, true), $tag)) {
    fclose($out);
    @unlink($outPath);
    fail(4, 'AUTHENTICATION FAILED while decrypting (the archive changed during the restore). Output removed.');
}
$pad = ord(substr($prev, -1));
if ($pad < 1 || $pad > 16 || strlen($prev) < $pad || substr($prev, -$pad) !== str_repeat(chr($pad), $pad)) {
    fclose($out);
    @unlink($outPath);
    fail(5, 'bad padding');
}
fwrite($out, substr($prev, 0, -$pad));
fclose($out);
exit(0);
