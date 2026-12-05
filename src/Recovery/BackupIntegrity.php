<?php

declare(strict_types=1);

namespace ITFlow\Recovery;

/**
 * Authentication of an admin-panel backup zip (IT-DS-8). Every entry of the zip (except the integrity entry itself) is listed with its
 * SHA-256 and the list is signed with an HMAC whose key is DERIVED from the install's settings key (never the key itself), so a zip whose
 * db.sql, uploads.zip, manifest or file list was changed after it was written no longer verifies. deploy/restore_admin_zip.sh checks it
 * (through the root-owned deploy/lib/backup_integrity_verify.php, which implements the same canonical form and must stay in step with
 * this class) before it imports anything, and refuses an unsigned or mismatching zip unless --allow-unsigned is given.
 *
 * The signature sits in its own clear-text entry, not inside the passphrase-encrypted manifest, so a restore that has no passphrase
 * (--admin-user mode) can still verify it with the target's own settings key.
 */
final class BackupIntegrity
{
    public const ENTRY = 'backup-integrity.json';
    public const VERSION = 1;
    private const CONTEXT = 'rivetit-backup-integrity-v1';

    /** The domain-separated signing key (raw bytes). */
    public static function deriveKey(string $settingsKey): string
    {
        return hash_hmac('sha256', self::CONTEXT, $settingsKey, true);
    }

    /** @param array<string,string> $hashes entry name => lowercase sha256 hex */
    public static function canonical(array $hashes): string
    {
        $names = array_map('strval', array_keys($hashes));
        sort($names, SORT_STRING);
        $out = self::CONTEXT . "\n";
        foreach ($names as $n) {
            $out .= $n . "\t" . $hashes[$n] . "\n";
        }
        return $out;
    }

    /** @param array<string,string> $hashes */
    public static function sign(array $hashes, string $settingsKey): string
    {
        return hash_hmac('sha256', self::canonical($hashes), self::deriveKey($settingsKey));
    }

    /**
     * @param array<string,string> $files entry name => local path of the file that goes into the zip under that name
     * @return string|null the JSON for backup-integrity.json, or null when there is no settings key to sign with
     */
    public static function build(array $files, string $settingsKey): ?string
    {
        if ($settingsKey === '') {
            return null;
        }
        $hashes = [];
        foreach ($files as $name => $path) {
            $h = is_file($path) ? hash_file('sha256', $path) : false;
            if ($h === false) {
                return null;
            }
            $hashes[(string) $name] = $h;
        }
        ksort($hashes, SORT_STRING);
        $json = json_encode([
            'v' => self::VERSION,
            'alg' => 'HMAC-SHA256',
            'files' => array_keys($hashes),
            'hmac' => self::sign($hashes, $settingsKey),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        return $json === false ? null : $json;
    }
}
