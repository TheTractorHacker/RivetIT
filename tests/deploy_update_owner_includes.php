<?php
declare(strict_types=1);
require_once __DIR__ . '/support/test_bootstrap.php';
/*
 * deploy/update.sh checks a list of folders before it runs the app's PHP as a privileged account. This follows every require/include from
 * scripts/update_cli.php through the files it loads and fails when one of them leads outside that list, so a new include cannot slip through.
 * It cannot see classes composer autoloads (src/ and vendor/ are therefore required by name) or a file name built only from variables.
 */
$root = dirname(__DIR__);
$sh = (string) file_get_contents("$root/deploy/update.sh");
preg_match('/^\s*for d in ([^;\n]+); do$/m', $sh, $m);
$checked = preg_split('/\s+/', trim($m[1] ?? ''));
$fails = 0;
$ok = static function (bool $c, string $l) use (&$fails): void { echo ($c ? 'PASS' : 'FAIL') . "  $l\n"; $fails += $c ? 0 : 1; };
$ok(count($checked) > 3, 'the folder list is readable from update.sh: ' . implode(' ', $checked));

// include expressions that name a file through a variable: each is here with what it can load
$variable = [
    'includes/composer_install.php|$vendor . \'/composer/autoload_files.php\' : []' => 'vendor',
    'includes/rmm_ui_render.php|__DIR__ . \'/\' . $__rmm_p23' => 'includes',
];
$normal = static function (string $p): string {
    $out = [];
    foreach (explode('/', $p) as $part) {
        if ($part === '..') { array_pop($out); } elseif ($part !== '' && $part !== '.') { $out[] = $part; }
    }

    return '/' . implode('/', $out);
};
$seen = [];
$unknown = [];
$reached = [];
$queue = ["$root/scripts/update_cli.php"];
while ($queue) {
    $file = array_pop($queue);
    if (isset($seen[$file]) || !is_file($file)) { continue; }
    $seen[$file] = true;
    $rel = substr($file, strlen($root) + 1);
    $reached[str_contains($rel, '/') ? strstr($rel, '/', true) : $rel] ??= $rel;
    if (preg_match('#^(vendor|plugins)/#', $rel)) { continue; }   // third-party trees are checked as a whole
    $tokens = token_get_all((string) file_get_contents($file));
    for ($i = 0, $n = count($tokens); $i < $n; $i++) {
        if (!is_array($tokens[$i]) || !in_array($tokens[$i][0], [T_REQUIRE, T_REQUIRE_ONCE, T_INCLUDE, T_INCLUDE_ONCE], true)) { continue; }
        $expr = '';
        for ($j = $i + 1; $j < $n && $tokens[$j] !== ';'; $j++) { $expr .= is_array($tokens[$j]) ? $tokens[$j][1] : $tokens[$j]; }
        $expr = trim($expr);
        preg_match_all('/([\'"])((?:(?!\1).)*\.php)\1/', $expr, $lit);
        $path = implode('', $lit[2]);
        if ($path === '' || str_contains($expr, '$') && !preg_match('/\$(_SERVER\[.DOCUMENT_ROOT.\]|root|appDir|app|__itflow_docroot)(?![A-Za-z0-9_])/', $expr)) {
            $unknown["$rel|$expr"] = true;
            continue;
        }
        $up = preg_match('/dirname\(\s*__DIR__\s*,\s*(\d+)\s*\)/', $expr, $d) ? (int) $d[1] : (preg_match('/dirname\(\s*__DIR__\s*\)/', $expr) ? 1 : 0);
        if (preg_match('/DOCUMENT_ROOT|\$(root|appDir|app|__itflow_docroot)(?![A-Za-z0-9_])/', $expr)) {
            $candidates = [$root . '/' . ltrim($path, '/')];
        } elseif (str_contains($expr, '__DIR__')) {
            $base = dirname($file);
            for ($k = 0; $k < $up; $k++) { $base = dirname($base); }
            $candidates = [$base . '/' . ltrim($path, '/')];
        } else {
            // relative: the including file's folder, or the working directory update_cli.php sets (scripts/)
            $candidates = [dirname($file) . '/' . $path, "$root/scripts/$path"];
        }
        foreach ($candidates as $c) {
            $c = $normal($c);
            if (is_file($c)) { $queue[] = $c; break; }
        }
        // a file that is not in the repository (an optional one, such as custom/) still names a folder the updater would load from
        if (!array_filter(array_map($normal, $candidates), 'is_file') && str_contains($path, '/')) {
            $c = $normal($candidates[0]);
            if (str_starts_with($c, "$root/")) { $rel2 = substr($c, strlen($root) + 1); $reached[str_contains($rel2, '/') ? strstr($rel2, '/', true) : $rel2] ??= "$rel2 (optional, loaded by $rel)"; }
        }
    }
}
$ok(count($seen) > 15, count($seen) . ' files followed from scripts/update_cli.php');
// composer's autoloader can load from these; vendor/ and plugins/ are checked as a whole
$reached['src'] ??= 'composer autoload (ITFlow\\)';
$ok(isset($reached['custom']), 'the optional custom/ include is seen');
$reached['vendor'] ??= 'composer autoload';
foreach ($reached as $top => $example) {
    // top-level PHP files and config.php are checked by name pattern
    if (str_ends_with((string) $top, '.php')) { continue; }
    $ok(in_array($top, $checked, true) || $top === 'config', "$top/ is checked (loaded: $example)");
}
foreach (array_keys($unknown) as $u) {
    $ok(isset($variable[$u]), "an include through a variable is accounted for: $u");
}
exit($fails === 0 ? 0 : 1);
