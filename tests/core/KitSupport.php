<?php

declare(strict_types=1);
require_once __DIR__ . '/../support/test_bootstrap.php';

/**
 * Shared plumbing for the RivetCore adapter conformance tests (the *ConformanceTest.php files here).
 *
 * The kit (RivetCore\Testing\*ConformanceTestCase) ships with RivetCore v1.0.0-rc.1 and later. Until the composer pin reaches
 * it, each conformance file declares a single skipped placeholder test instead of the real class, so the suite stays green and
 * the skip message says why. See rivet-core docs/conformance.md.
 */
// Stand-ins for functions.php (which needs a whole app bootstrap); same 'ENC:' convention as SharedModulesShimTest.php so the files can share a process.
if (!function_exists('encryptSetting')) {
    function encryptSetting(string $p): string { return $p === '' ? '' : 'ENC:' . $p; }
}
if (!function_exists('decryptSetting')) {
    function decryptSetting(string $c): string { return str_starts_with($c, 'ENC:') ? substr($c, 4) : $c; }
}

final class KitSupport
{
    public const MISSING = 'RivetCore conformance kit not available (needs rivet/rivet-core >= 1.0.0-rc.1, or RIVETCORE_PHPUNIT_AUTOLOAD pointing at a Core checkout that has src/Testing/*ConformanceTestCase).';

    public static function has(string $kitClass): bool
    {
        return class_exists($kitClass);
    }

    /** Scratch database handle (never production); skips the calling test when RIVETCORE_TEST_DB_NAME is not set. */
    public static function db(): \ITFlow\Core\Adapter\Database\MysqliDatabaseAdapter
    {
        static $adapter = null;
        if ($adapter === null) {
            $name = getenv('RIVETCORE_TEST_DB_NAME');
            if (!$name) {
                throw new \PHPUnit\Framework\SkippedWithMessageException('RIVETCORE_TEST_DB_NAME not set (scratch DB required).');
            }
            // IT-RT5: scratch database only, and never the host's own server (same shared guard as every other test).
            if (!str_contains(strtolower($name), 'scratch')) {
                throw new \PHPUnit\Framework\SkippedWithMessageException('RIVETCORE_TEST_DB_NAME must contain "scratch" (refusing to touch a database that is not obviously throwaway).');
            }
            require_once __DIR__ . '/../support/test_db_guard.php';
            $host = getenv('RIVETCORE_TEST_DB_HOST') ?: 'localhost';
            $sock = (string) (getenv('RIVETCORE_TEST_DB_SOCK') ?: '');
            $why = rivetitTestHostDbReason($host, $sock, getenv('RIVETCORE_TEST_DB_PORT') ? (int) getenv('RIVETCORE_TEST_DB_PORT') : null);
            if ($why !== null) {
                throw new \PHPUnit\Framework\SkippedWithMessageException('Refusing: ' . $why . ' (set RIVETCORE_TEST_DB_SOCK / RIVETCORE_TEST_DB_HOST+PORT to a private server).');
            }
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
            $m = new \mysqli($host, getenv('RIVETCORE_TEST_DB_USER') ?: 'root', getenv('RIVETCORE_TEST_DB_PASS') ?: '', $name, getenv('RIVETCORE_TEST_DB_PORT') ? (int) getenv('RIVETCORE_TEST_DB_PORT') : 3306, $sock !== '' ? $sock : null);
            $m->set_charset('utf8mb4');
            $m->query("SET SESSION sql_mode=''");
            $GLOBALS['mysqli'] = $m;
            $adapter = new \ITFlow\Core\Adapter\Database\MysqliDatabaseAdapter($m);
        }

        return $adapter;
    }
}
