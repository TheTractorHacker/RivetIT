<?php
require_once __DIR__ . '/support/test_bootstrap.php';

/*
 * CSV and file handlers follow department access. Every download_* / export_* handler under agent/post that reads a department, asset or
 * vendor name checks both the role and the department. Source scan, no database.
 */

// handler => why it needs no department check
$exceptions = [
    'export_clients_csv' => 'takes no id; the list itself is limited to the person\'s departments',
];

/** @return array<string,string> handler name => its block */
$handlers = static function (string $source): array {
    $out = [];
    preg_match_all('/isset\(\$_(?:GET|POST|REQUEST)\[[\'"]((?:download|export)_[a-z_0-9]+)[\'"]\]/', $source, $m, PREG_OFFSET_CAPTURE);
    foreach ($m[1] as [$name, $at]) {
        $start = strpos($source, '{', $at);
        for ($i = $start, $depth = 0, $n = strlen($source); $i < $n; ++$i) {
            $depth += $source[$i] === '{' ? 1 : ($source[$i] === '}' ? -1 : 0);
            if ($depth === 0) {
                break;
            }
        }
        $out[$name] = substr($source, $start, $i - $start + 1);
    }

    return $out;
};

$fail = 0;
$check = static function (bool $ok, string $what) use (&$fail): void {
    echo ($ok ? 'PASS  ' : 'FAIL  ') . $what . "\n";
    $fail += $ok ? 0 : 1;
};

$seen = 0;
$missing = [];
foreach (glob(dirname(__DIR__) . '/agent/post/*.php') as $file) {
    foreach ($handlers((string) file_get_contents($file)) as $name => $body) {
        ++$seen;
        if (!preg_match('/client_name|asset_name|vendor_name/', $body) || isset($exceptions[$name])) {
            continue;
        }
        $role = (bool) preg_match('/enforce(User|Asset|Vendor)Permission\(/', $body);
        $department = (bool) preg_match('/enforce(ClientAccess|VendorPermission)\(/', $body);
        if (!$role || !$department) {
            $missing[] = basename($file) . " $name" . ($role ? '' : ' (no role check)') . ($department ? '' : ' (no department check)');
        }
    }
}
$check($seen >= 20, "read the handlers ($seen)");
$check($missing === [], 'each one that reads a name checks role and department' . ($missing === [] ? '' : ': ' . implode('; ', $missing)));

echo $fail === 0 ? "ALL PASS\n" : "$fail FAILED\n";
exit($fail === 0 ? 0 : 1);
