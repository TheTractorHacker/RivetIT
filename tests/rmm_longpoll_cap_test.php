<?php
// IT-RMM-7: one concurrent long poll per device credential.
require_once __DIR__ . '/support/test_bootstrap.php';
require_once __DIR__ . '/../includes/rmm_longpoll_guard.php';

$fail = 0;
function chk(string $n, bool $ok): void { global $fail; echo ($ok ? 'ok   ' : 'FAIL ') . $n . "\n"; if (!$ok) { $fail++; } }

$held = [];
$locks = new class($held) {
    public array $h;
    public function __construct(array &$h) { $this->h = &$h; }
    public function acquire(string $n, int $ttl): object {
        $ok = !isset($this->h[$n]); if ($ok) { $this->h[$n] = true; }
        $h = &$this->h;
        return new class($ok, $n, $h) {
            public function __construct(private bool $ok, private string $n, private array &$h) {}
            public function held(): bool { return $this->ok; }
            public function release(): void { if ($this->ok) { unset($this->h[$this->n]); } }
        };
    }
};
chk('first poll for credential A gets the slot', rivetRmmLongPollAcquire('Bearer ' . str_repeat('A', 64), $locks));
chk('second concurrent poll for A is denied', !rivetRmmLongPollAcquire('Bearer ' . str_repeat('A', 64), $locks));
chk('credential B is independent', rivetRmmLongPollAcquire('Bearer ' . str_repeat('B', 64), $locks));
chk('no credential never waits for a slot', rivetRmmLongPollAcquire('', $locks));

$_GET = ['wait' => '5'];
rivetRmmLongPollGate('agent_jobs', 'GET', 'Bearer ' . str_repeat('A', 64), $locks ?? null);
chk('gate drops wait when slot is taken', !isset($_GET['wait']));
$_GET = ['wait' => '5'];
rivetRmmLongPollGate('agent_checkin', 'GET', 'Bearer ' . str_repeat('A', 64));
chk('gate ignores other endpoints', isset($_GET['wait']));
$_GET = ['wait' => '5'];
rivetRmmLongPollGate('agent_jobs', 'POST', 'Bearer ' . str_repeat('A', 64));
chk('gate ignores POST', isset($_GET['wait']));

// IT-RT2 (IT-RMM-7): the slot is keyed on the token, so spelling the header differently does not give a second slot
$T = str_repeat('C', 64);
chk('token C first poll', rivetRmmLongPollAcquire("Bearer $T", $locks));
foreach (['Bearer  ' . $T, "Bearer\t$T", "Bearer $T\n", "Bearer $T ", ' Bearer ' . $T, 'bearer ' . $T, 'BEARER ' . $T, "Bearer\n $T"] as $v) {
    chk('variant ' . json_encode($v) . ' shares the slot (denied)', !rivetRmmLongPollAcquire($v, $locks));
}
chk('a different token is independent', rivetRmmLongPollAcquire('Bearer ' . str_repeat('D', 64), $locks));
chk('the token is case sensitive (a different token)', rivetRmmLongPollAcquire('Bearer ' . strtolower($T), $locks));
chk('garbage credential never waits for a slot', rivetRmmLongPollAcquire('Bearer short', $locks) && rivetRmmLongPollAcquire('Bearer short', $locks));
chk('non-bearer scheme never takes a slot', rivetRmmLongPollAcquire('Basic ' . $T, $locks) && rivetRmmLongPollAcquire('Basic ' . $T, $locks));
// rivetRmmRawAuthorization(): server variable, redirect variable, then getallheaders()
unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
chk('no header: empty', rivetRmmRawAuthorization() === '');
$_SERVER['REDIRECT_HTTP_AUTHORIZATION'] = 'Bearer R';
chk('redirect variable is read', rivetRmmRawAuthorization() === 'Bearer R');
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer H';
chk('HTTP_AUTHORIZATION wins', rivetRmmRawAuthorization() === 'Bearer H');
// the gate drops wait for a spelling variant of a held credential
$_GET = ['wait' => '5'];
rivetRmmLongPollGate('agent_jobs', 'GET', "bearer\t$T", $locks);
chk('gate drops wait for a whitespace/case variant of a held credential', !isset($_GET['wait']));
// the authenticator and the gate agree: the same regex family
require_once __DIR__ . '/support/core_src.php';
$coreDir = rivetTestCoreSrc();   // IT-RT3: the vendored Core first
$core = $coreDir !== null ? $coreDir . '/Rmm/RmmProtocol.php' : '';
if ($core === '' || !is_file($core)) {
    echo "SKIP  Core cross-check: RmmProtocol.php not found - NOT a pass\n";
} else {
    chk('Core RmmProtocol defines DEVICE_TOKEN_BEARER_RE in the form this test reads', preg_match("/DEVICE_TOKEN_BEARER_RE = '([^']+)'/", (string) file_get_contents($core), $mm) === 1);
    foreach (isset($mm[1]) ? ["Bearer $T", "Bearer  $T", "Bearer\t$T", "Bearer $T\n"] : [] as $v) {
        $coreAccepts = preg_match($mm[1], $v, $m1) === 1;
        chk('every spelling Core accepts the gate also keys by token: ' . json_encode($v), !$coreAccepts || rivetRmmLongPollToken($v) === $m1[1]);
    }
}
exit($fail ? 1 : 0);
