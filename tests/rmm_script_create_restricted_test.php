<?php
// IT-RMM-4 interim guard
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/../src/Core/Adapter/Endpoint/ScriptLibraryPolicy.php';
use ITFlow\Core\Adapter\Endpoint\ScriptLibraryPolicy as P;
$f = 0;
function t(string $n, bool $g, bool $w) { global $f; echo ($g === $w ? 'ok   ' : 'FAIL ') . $n . "\n"; if ($g !== $w) { $f++; } }
t('restricted POST scripts blocked', P::blocksRestrictedWrite('POST', ['scripts'], [5]), true);
t('restricted with empty client list blocked', P::blocksRestrictedWrite('POST', ['scripts'], []), true);
t('unrestricted POST scripts allowed', P::blocksRestrictedWrite('POST', ['scripts'], null), false);
t('restricted GET scripts allowed', P::blocksRestrictedWrite('GET', ['scripts'], [5]), false);
t('restricted POST device action allowed', P::blocksRestrictedWrite('POST', ['12', 'scripts'], [5]), false);
t('restricted POST scripts/{id}/restore left to core', P::blocksRestrictedWrite('POST', ['scripts', '3', 'restore'], [5]), false);
exit($f ? 1 : 0);
