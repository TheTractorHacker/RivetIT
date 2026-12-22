<?php

declare(strict_types=1);
require_once __DIR__ . '/../support/test_bootstrap.php';   // RR4-9: the common test bootstrap (never reach the live Redis)

require_once __DIR__ . '/KitSupport.php';
require_once dirname(__DIR__, 2) . '/includes/nav_manifest.php';

use PHPUnit\Framework\TestCase;

if (!KitSupport::has(\RivetCore\Testing\NavigationConformanceTestCase::class)) {
    /** Placeholder until the pinned RivetCore carries the navigation kit (rc.85). */
    final class NavigationConformanceTest extends TestCase
    {
        public function testKitIsAvailable(): void
        {
            $this->markTestSkipped(KitSupport::MISSING);
        }
    }

    return;
}

use RivetCore\Navigation\ManifestContext;
use RivetCore\Navigation\Navigation;
use RivetCore\Testing\NavigationConformanceTestCase;

/** RivetIT's adapter (includes/nav_manifest.php) against the shared navigation manifest. */
final class NavigationConformanceTest extends NavigationConformanceTestCase
{
    protected function edition(): string
    {
        return 'it';
    }

    protected function fullContext(): ManifestContext
    {
        return rivetNavContext(static fn (): bool => true, static fn (): bool => true, static fn (): bool => true, ['hypervisor_host' => true]);
    }

    protected function urlForEntry(string $entryId): ?string
    {
        return rivetNavUrl($entryId);
    }

    /** Manifest tabs RivetIT has no page for (they are left out of the strip and the sidebar, never linked). */
    private const UNBUILT_TABS = ['security/endpoints', 'security/reports'];

    public function testEveryTabOfEveryEntryMapsToAUrl(): void
    {
        foreach (Navigation::visible($this->fullContext()) as $hub) {
            foreach ($hub['entries'] as $e) {
                foreach ($e['tabs'] as $tab) {
                    if (in_array($e['id'] . '/' . $tab['id'], self::UNBUILT_TABS, true)) {
                        $this->assertNull(rivetNavUrl($e['id'], $tab['id']));
                        continue;
                    }
                    $this->assertNotNull(rivetNavUrl($e['id'], $tab['id']), 'no URL for ' . $e['id'] . '/' . $tab['id']);
                }
            }
        }
    }

    public function testEveryMappedPageFileExists(): void
    {
        foreach (rivetNavUrls() as $entry => $u) {
            foreach (array_merge($u['tabs'] ?? [], isset($u['url']) ? [$u['url']] : []) as $url) {
                $path = dirname(__DIR__, 2) . parse_url($url, PHP_URL_PATH);
                $this->assertFileExists($path, $entry . ' -> ' . $url);
            }
        }
    }

    public function testPageFileLocatesItsEntryAndTab(): void
    {
        $this->assertSame(['security', 'wazuh'], rivetNavLocate('security_wazuh.php'));
        $this->assertSame(['configuration', 'drift'], rivetNavLocate('config_drift.php'));
        $this->assertSame(['alerts', 'open'], rivetNavLocate('alerts.php'));
        $this->assertSame(['alerts', 'agent_alerts'], rivetNavLocate('alerts.php', ['source' => 'agent']));
        $this->assertSame(['alerts', 'log_rules'], rivetNavLocate('rmm_log_rules.php'));
        $this->assertSame(['automation', 'scripts'], rivetNavLocate('rmm_scripts.php'));
        $this->assertSame(['automation', 'starter_pack'], rivetNavLocate('rmm_starter_pack.php'));
        $this->assertNull(rivetNavLocate('tickets.php'));
    }

    public function testStarterPackNeedsAdminGateAndLogRulesNeedLogsSwitch(): void
    {
        $noAdmin = rivetNavContext(static fn (): bool => true, static fn (): bool => true, static fn (string $g): bool => $g !== 'admin');
        $tabs = [];
        foreach (Navigation::visible($noAdmin) as $hub) {
            foreach ($hub['entries'] as $e) {
                if ($e['id'] === 'automation') {
                    $tabs = array_column($e['tabs'], 'id');
                }
            }
        }
        $this->assertNotContains('starter_pack', $tabs);
        $this->assertContains('policies', $tabs);

        $noLogs = rivetNavContext(static fn (string $s): bool => $s !== 'logs', static fn (): bool => true, static fn (): bool => true);
        foreach (Navigation::visible($noLogs) as $hub) {
            foreach ($hub['entries'] as $e) {
                if ($e['id'] === 'alerts') {
                    $this->assertNotContains('log_rules', array_column($e['tabs'], 'id'));
                }
            }
        }
    }

    public function testMigratedEntriesAreKnownToTheManifest(): void
    {
        $ids = [];
        foreach (\RivetCore\Navigation\NavigationManifest::entries() as $e) {
            $ids[] = $e->id;
        }
        foreach (rivetNavMigrated() as $m) {
            $this->assertContains($m, $ids);
        }
    }

    public function testExtraAbilitiesHidePatchSoftwareAndLogsTabs(): void
    {
        $only = static fn (array $allowed): \Closure => static fn (string $a): bool => in_array($a, $allowed, true);
        $ctx = rivetNavContext(static fn (): bool => true, $only(['patch.view']), static fn (): bool => true);
        $ids = [];
        foreach (rivetNavResolve($ctx, false) as $hub) {
            foreach ($hub['entries'] as $e) {
                if ($e['id'] === 'patching_software') {
                    $ids = array_column($e['tabs'], 'id');
                }
                $this->assertNotSame('logs', $e['id'], 'Logs needs job.run_saved');
            }
        }
        $this->assertSame(['patch_compliance', 'patch_approvals', 'patch_policies'], $ids);
        $none = rivetNavContext(static fn (): bool => true, static fn (): bool => false, static fn (): bool => true);
        foreach (rivetNavResolve($none, false) as $hub) {
            foreach ($hub['entries'] as $e) {
                $this->assertNotContains($e['id'], ['patching_software', 'logs']);
            }
        }
    }

    public function testAssetsIsOneEntryWithActiveAndTrashTabs(): void
    {
        $find = static function (\RivetCore\Navigation\ManifestContext $c): array {
            foreach (rivetNavResolve($c, false) as $hub) {
                foreach ($hub['entries'] as $e) {
                    if ($e['id'] === 'assets') {
                        return array_column($e['tabs'], 'id');
                    }
                }
            }
            return [];
        };
        $this->assertSame(['active', 'trash'], $find($this->fullContext()));
        $noTrash = rivetNavContext(static fn (): bool => true, static fn (): bool => true, static fn (string $g): bool => $g !== 'assets.level3');
        $this->assertSame(['active'], $find($noTrash));
        $this->assertSame(['assets', 'trash'], rivetNavLocate('asset_trash.php'));
        $this->assertSame(['assets', 'active'], rivetNavLocate('rmm_assets.php'));
    }

    public function testEverySourceHasAnExistingListPage(): void
    {
        $sources = rivetNavUrls()['assets']['sources'];
        foreach (\RivetCore\Navigation\AssetSources::all() as $s) {
            $this->assertArrayHasKey($s['id'], $sources, 'no list for source ' . $s['id']);
            $this->assertFileExists(dirname(__DIR__, 2) . parse_url($sources[$s['id']], PHP_URL_PATH));
        }
    }
}
