<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
/* Shared helpers for the IT-DS batch F regression tests. No DB and no network unless a test opts in. */
$GLOBALS['dsF_fails'] = 0;
function dsF_ok(bool $c, string $label): void { echo ($c ? 'PASS' : 'FAIL') . "  $label\n"; if (!$c) { $GLOBALS['dsF_fails']++; } }
function dsF_done(): never { echo $GLOBALS['dsF_fails'] === 0 ? "ALL PASS\n" : "FAILURES: {$GLOBALS['dsF_fails']}\n"; exit($GLOBALS['dsF_fails'] === 0 ? 0 : 1); }
/** Source text of one top-level function in a file (so a test can run it without loading the whole app). */
function dsF_function_source(string $file, string $name): string
{
    $src = (string) file_get_contents($file);
    if (!preg_match('/^function\s+' . preg_quote($name, '/') . '\s*\(/m', $src, $m, PREG_OFFSET_CAPTURE)) { throw new RuntimeException("function $name not found in $file"); }
    $start = $m[0][1];
    $open = strpos($src, '{', $start);
    $depth = 0; $len = strlen($src);
    for ($i = $open; $i < $len; $i++) {
        $c = $src[$i];
        if ($c === '{') { $depth++; } elseif ($c === '}') { $depth--; if ($depth === 0) { return substr($src, $start, $i - $start + 1); } }
        elseif ($c === '"' || $c === "'") { $q = $c; for ($i++; $i < $len && $src[$i] !== $q; $i++) { if ($src[$i] === '\\') { $i++; } } }
    }
    throw new RuntimeException("unterminated function $name");
}
function dsF_load_function(string $file, string $name): void { if (!function_exists($name)) { eval(dsF_function_source($file, $name)); } }
