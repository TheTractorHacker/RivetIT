<?php
require_once __DIR__ . '/support/test_bootstrap.php';

/*
 * No form inside a form, anywhere in the app's PHP. A browser drops the inner tag, so its fields and buttons go out with the outer form
 * ("Save changes" once removed the connection that way). Reads source with comments removed; a call to a helper that prints a whole form
 * counts as one. No database.
 */

$helpers = 'rivetRmmAutoActionForm|rivetRmmUiDsActionForm|rivetRmmUiMeshMapForm|rivetRmmPatchActionForm|rivetAgentFeedPublishForm|rivetRmmAutoInstallScopeForm|rivetRmmSwRunForm';

/** @return list<string> what sits inside another form, as "line: text" */
$scan = static function (string $source) use ($helpers): array {
    $code = '';
    foreach (token_get_all($source) as $t) {
        if (is_array($t)) {
            $code .= in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true) ? str_repeat("\n", substr_count($t[1], "\n")) : $t[1];
        } else {
            $code .= $t;
        }
    }
    preg_match_all('~<form\b|</form\s*>|(?<!function )\b(?:' . $helpers . ')\(~i', $code, $m, PREG_OFFSET_CAPTURE);
    $depth = 0;
    $hits = [];
    foreach ($m[0] as [$found, $at]) {
        if (stripos($found, '</form') === 0) {
            $depth = max(0, $depth - 1);
            continue;
        }
        $isTag = $found[0] === '<';
        if ($depth > 0) {
            $hits[] = (substr_count($code, "\n", 0, $at) + 1) . ': ' . $found;
        }
        $depth += $isTag ? 1 : 0;
    }

    return $hits;
};

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};

$check(count($scan('<form><p></p><form></form></form>')) === 1 && count($scan('<?php $o = "<form>" . rivetRmmAutoActionForm("a") . "</form>";')) === 1, 'the scan finds a nested form and a nested helper');
$check($scan('<form></form><?php /* <form> */ $o = "<form></form>" . rivetRmmAutoActionForm("a");') === [], 'and leaves siblings and comments alone');

$root = dirname(__DIR__);
$files = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
    new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
    static fn (SplFileInfo $f): bool => !($f->isDir() && in_array($f->getFilename(), ['vendor', 'tests', 'plugins', 'libs', 'node_modules', '.git', 'uploads', 'backups'], true))
));
$found = [];
$count = 0;
foreach ($files as $file) {
    if (!str_ends_with((string) $file, '.php')) {
        continue;
    }
    ++$count;
    foreach ($scan((string) file_get_contents((string) $file)) as $hit) {
        $found[] = substr((string) $file, strlen($root) + 1) . ':' . $hit;
    }
}
$check($count > 300, "read the app's files ($count)");
$check($found === [], 'no form inside a form' . ($found === [] ? '' : ': ' . implode('; ', $found)));

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
