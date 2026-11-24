<?php

/*
 * IT-RT2 (scripts/setup_cli.php): a fresh install adopts an existing key file, and with no override the key file is the host's LIVE
 * /etc/rivetit/keys.json. A scratch or test install on a host that has a live key ring therefore encrypted its settings under the live key.
 * setup_cli.php now stops before it writes anything when the database name looks like a scratch/test one and the key file is not explicitly
 * chosen (--keyfile=<path> or RIVETIT_KEYFILE) or is the live one.
 */

/**
 * @param string|null $explicit  the key file path from --keyfile or the RIVETIT_KEYFILE environment variable (null/'' = none given)
 * @return string|null an error message when the install must not go on, null when it may
 */
function rivetSetupKeyfileGuard(string $database, ?string $explicit, string $livePath = '/etc/rivetit/keys.json'): ?string
{
    if (preg_match('/scratch|test|tmp|demo|sandbox/i', $database) !== 1) {
        return null;
    }
    $explicit = trim((string) $explicit);
    if ($explicit === '') {
        return "Refusing to install into '$database': it looks like a scratch/test database, and no key file was chosen, so the install would adopt (or create) the live key ring at $livePath.\n"
            . "Give it its own: --keyfile=/path/to/scratch-keys.json (or export RIVETIT_KEYFILE=...). The file is created there when it does not exist.\n";
    }
    $norm = static function (string $p): string {
        $real = @realpath($p);
        if ($real !== false) {
            return $real;
        }
        $dir = @realpath(dirname($p));

        return ($dir !== false ? $dir : dirname($p)) . '/' . basename($p);
    };
    if ($norm($explicit) === $norm($livePath) || str_starts_with($norm($explicit), rtrim(dirname($norm($livePath)), '/') . '/')) {
        return "Refusing to install into '$database': the key file '$explicit' is the live key location ($livePath or its folder). A scratch/test install must use its own key file.\n";
    }

    return null;
}
