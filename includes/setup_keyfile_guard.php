<?php

/*
 * IT-RT2 / IT-RT3 (scripts/setup_cli.php, setup/index.php): a fresh install adopts an existing key file, and with no override the key file is the
 * host's LIVE /etc/rivetit/keys.json. A scratch or test install on a host that has a live key ring therefore encrypted its settings under the live key.
 *
 * IT-RT3: the first guard guessed "scratch" from the database name (/scratch|test|tmp|demo|sandbox/), which (a) missed names like rivetit, itflow_beta2 or
 * qa_copy and (b) blocked deploy/install.sh for a production domain whose derived name contains "test" or "demo". The property that matters does not
 * depend on the name: a NEW install must not silently adopt a key file that already exists. So the guard looks at the key file itself:
 *
 *   - the file this install would use is --keyfile / RIVETIT_KEYFILE, else the live path;
 *   - if that file already exists the install stops, unless the operator says so with --use-existing-keyfile (deploy/install.sh does: a production
 *     box shares one key ring across its instances); the message names the file and both ways out;
 *   - if it does not exist it is created (the normal first install), whatever the database is called.
 */

/**
 * Make a --keyfile / RIVETIT_KEYFILE value absolute (against $cwd, the directory the operator ran the command from) and refuse a location inside the
 * application tree (a key file under the web root can be served or overwritten by the app).
 *
 * @return array{0:string,1:?string} [absolute path ('' when none given), error message or null]
 */
function rivetSetupKeyfileResolve(string $value, string $cwd, string $appRoot): array
{
    $value = trim($value);
    if ($value === '') {
        return ['', null];
    }
    if ($value[0] !== '/') {
        $value = rtrim($cwd, '/') . '/' . $value;
    }
    $parts = [];
    foreach (explode('/', $value) as $seg) {   // collapse "." and ".." textually, then resolve the parent's symlinks
        if ($seg === '' || $seg === '.') {
            continue;
        }
        if ($seg === '..') {
            array_pop($parts);
            continue;
        }
        $parts[] = $seg;
    }
    $abs = '/' . implode('/', $parts);
    // IT-RT4: resolve symlinks in the longest EXISTING prefix (not only the immediate parent), so "/x/applink/newdir/k.json" with applink -> the app
    // folder and newdir not yet created is seen for what it is (the install would mkdir -p inside the web root).
    $rest = [];
    $probe = $abs;
    while ($probe !== '' && $probe !== '/' && @realpath($probe) === false) {
        array_unshift($rest, basename($probe));
        $probe = dirname($probe);
    }
    $base = $probe === '' ? '/' : (@realpath($probe) ?: $probe);
    $abs = rtrim($base, '/') . ($rest !== [] ? '/' . implode('/', $rest) : '');
    if ($abs === '') {
        $abs = '/';
    }
    $root = @realpath($appRoot);
    $root = $root !== false ? rtrim($root, '/') : rtrim($appRoot, '/');
    if ($root !== '' && ($abs === $root || str_starts_with($abs, $root . '/'))) {
        return [$abs, "Refusing the key file '$abs': it is inside the application folder ($root). Keep it outside the web root, for example /etc/rivetit/keys.json (a root-owned directory such as /etc/rivetit; not /var/lib/rivetit, which the backup tooling uses).\n"];
    }

    return [$abs, null];
}

/**
 * @param string|null $explicit  the (absolute) key file path from --keyfile or RIVETIT_KEYFILE (null/'' = none given: the live path is used)
 * @param bool $allowExisting    --use-existing-keyfile: the operator wants this install on the existing key file
 * @return string|null an error message when the install must not go on, null when it may
 */
function rivetSetupKeyfileGuard(string $database, ?string $explicit, bool $allowExisting = false, string $livePath = '/etc/rivetit/keys.json'): ?string
{
    if ($allowExisting) {
        return null;
    }
    $explicit = trim((string) $explicit);
    $path = $explicit !== '' ? $explicit : $livePath;
    if (!file_exists($path)) {
        return null;
    }

    return "Refusing to install '$database': a key file already exists at $path"
        . ($explicit === '' ? ' (the host\'s live key ring)' : '') . ", so this install would encrypt its settings under that existing key ring.\n"
        . "  - To give this install its own key file: --keyfile=/path/to/its-own-keys.json (or export RIVETIT_KEYFILE=...); the file is created there.\n"
        . "  - To deliberately use the existing key ring (for example a second instance on a production box): add --use-existing-keyfile.\n";
}
