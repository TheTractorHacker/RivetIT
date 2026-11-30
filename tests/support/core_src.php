<?php
declare(strict_types=1);
/**
 * IT-RT3: where a test reads RivetCore's source from. The Core this checkout actually ships is vendor/rivet/rivet-core/src; only when that is
 * absent (a scratch worktree without vendor/) fall back to RIVET_CORE_SRC, then the shared dev checkout, and say which one was used so a result
 * is never silently validated against a different Core than the one that ships. Returns null when none exists.
 */
function rivetTestCoreSrc(): ?string
{
    $root = dirname(__DIR__, 2);
    foreach (['vendor' => $root . '/vendor/rivet/rivet-core/src', 'RIVET_CORE_SRC' => (string) getenv('RIVET_CORE_SRC'), 'dev checkout' => '/home/sysadmin/rivet-core/src'] as $label => $dir) {
        if ($dir !== '' && is_dir($dir)) {
            fwrite(STDERR, "note: Core source for this test: $label ($dir)\n");

            return $dir;
        }
    }

    return null;
}
